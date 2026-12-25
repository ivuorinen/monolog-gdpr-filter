<?php

/**
 * Laravel Middleware for GDPR-compliant logging using MonologGdprFilter.
 * This middleware logs HTTP requests and responses while filtering out sensitive data
 * according to GDPR guidelines.
 */

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Laravel\Middleware;

use JsonException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware for GDPR-compliant request/response logging.
 *
 * This middleware automatically logs HTTP requests and responses
 * with GDPR filtering applied to sensitive data.
 *
 * Both entries are masked as log context, so configured field paths and custom callbacks
 * apply. Paths start at the top of the entry, for example "body.password" or "query.token".
 *
 * @api
 */
class GdprLogMiddleware
{
    private const string LOG_MESSAGE_HTTP_RESPONSE = 'HTTP Response';

    /**
     * Longest response body, in bytes, that is written to the log.
     */
    private const int MAX_BODY_BYTES = 1000;

    protected GdprProcessor $processor;

    public function __construct(GdprProcessor $processor)
    {
        $this->processor = $processor;
    }

    /**
     * Handle an incoming request.
     *
     * @param Request $request
     * @param Closure $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $startTime = microtime(true);

        // Log the incoming request
        $this->logRequest($request);

        // Process the request
        $response = $next($request);

        // Log the response
        $this->logResponse($request, $response, $startTime);

        return $response;
    }

    /**
     * Log the incoming request with GDPR filtering.
     */
    protected function logRequest(Request $request): void
    {
        $requestData = [
            'method' => $request->method(),
            'url' => $this->loggableUrl($request),
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'headers' => $this->filterHeaders($request->headers->all()),
            'query' => $request->query(),
            'body' => $this->getRequestBody($request),
        ];

        // Apply GDPR filtering to the entire request data
        $filteredData = $this->processor->getOrchestrator()->processContext($requestData);

        $this->processor->logMasked(
            $filteredData,
            static fn(array $context) => Log::info('HTTP Request', $context)
        );
    }

    /**
     * Build the URL in a form the patterns can match.
     *
     * Percent-encoding hides values: an address written with %40 does not look like an email.
     * The query is masked as "query" first, so that a field path such as "query.token" also
     * covers the copy of that value in the URL.
     *
     * Control characters stay encoded. Laravel writes line breaks as they are, and a decoded one
     * would let a request add a forged line to the log.
     */
    private function loggableUrl(Request $request): string
    {
        $url = rawurldecode($request->url());
        $query = $this->processor->getOrchestrator()->processContext([
            'query' => $request->query(),
        ])['query'] ?? null;

        if (is_array($query) && $query !== []) {
            $url .= '?' . urldecode(http_build_query($query, '', '&'));
        }

        return (string) preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static fn(array $match): string => rawurlencode($match[0]),
            $url
        );
    }

    /**
     * Log the response with GDPR filtering.
     *
     * @param \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\Response $response
     */
    protected function logResponse(Request $request, mixed $response, float $startTime): void
    {
        $duration = round((microtime(true) - $startTime) * 1000.0, 2);

        $responseData = [
            'method' => $request->method(),
            'url' => $this->loggableUrl($request),
            'status' => $response->getStatusCode(),
            'duration_ms' => $duration,
            'memory_mb' => round((float) memory_get_peak_usage(true) / 1048576.0, 2),
            'content_length' => $response->headers->get('Content-Length'),
            'response_headers' => $this->filterHeaders($response->headers->all()),
        ];

        // Only log response body for errors or if specifically configured
        if ($response->getStatusCode() >= 400 && Config::get('gdpr.log_error_responses', false)) {
            $responseData['body'] = $this->getResponseBody($response);
        }

        // Apply GDPR filtering
        $filteredData = $this->processor->getOrchestrator()->processContext($responseData);

        $this->processor->logMasked(
            $filteredData,
            static fn(array $context) => match (true) {
                $response->getStatusCode() >= 500 =>
                    Log::error(self::LOG_MESSAGE_HTTP_RESPONSE, $context),
                $response->getStatusCode() >= 400 =>
                    Log::warning(self::LOG_MESSAGE_HTTP_RESPONSE, $context),
                default => Log::info(self::LOG_MESSAGE_HTTP_RESPONSE, $context)
            }
        );
    }

    /**
     * Get request body safely.
     *
     * Form fields are read with post(). all() would add the query parameters and the uploaded
     * files, and a query value masked as "query.token" would reappear as "body.token".
     */
    protected function getRequestBody(Request $request): mixed
    {
        // Only log body for specific content types and methods
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return null;
        }

        $contentType = (string) $request->headers->get('Content-Type');

        if (str_contains($contentType, 'application/json')) {
            return $request->json()->all();
        }

        if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
            return Arr::except((array) $request->post(), ['_token']);
        }

        if (str_contains($contentType, 'multipart/form-data')) {
            // Don't log file uploads, just the form fields
            return Arr::except((array) $request->post(), ['_token'])
                + ['files' => array_keys($request->allFiles())];
        }

        return null;
    }

    /**
     * Get response body safely.
     *
     * Text is masked before it is shortened. Cutting first can split a card number at the
     * limit, and the remaining digits no longer match any pattern.
     */
    protected function getResponseBody(mixed $response): mixed
    {
        if (!method_exists($response, 'getContent')) {
            return null;
        }

        $content = $response->getContent();

        $contentType = $response instanceof Response
            ? (string) $response->headers->get('Content-Type')
            : '';

        // Try to decode JSON responses
        if (str_contains($contentType, 'application/json')) {
            try {
                return json_decode((string) $content, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return ['error' => 'Invalid JSON response'];
            }
        }

        // For other content types, limit length to prevent massive logs
        $masked = $this->processor->regExpMessage((string) $content);

        return strlen($masked) > self::MAX_BODY_BYTES
            ? mb_strcut($masked, 0, self::MAX_BODY_BYTES, 'UTF-8') . '...'
            : $masked;
    }

    /**
     * Filter sensitive headers.
     *
     * A header with a numeric name has an integer key.
     *
     * @param array<array-key, mixed> $headers
     * @return array<array-key, mixed>
     */
    protected function filterHeaders(array $headers): array
    {
        $sensitiveHeaders = [
            'authorization',
            'proxy-authorization',
            'x-api-key',
            'x-auth-token',
            'x-csrf-token',
            'x-xsrf-token',
            'cookie',
            'set-cookie',
            'php-auth-user',
            'php-auth-pw',
        ];

        $filtered = [];
        foreach ($headers as $name => $value) {
            $filtered[$name] = in_array(strtolower((string) $name), $sensitiveHeaders, true)
                ? [MaskConstants::MASK_FILTERED]
                : $value;
        }

        return $filtered;
    }
}

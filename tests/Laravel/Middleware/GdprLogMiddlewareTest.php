<?php

declare(strict_types=1);

namespace Tests\Laravel\Middleware;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\Laravel\Middleware\GdprLogMiddleware;
use Ivuorinen\MonologGdprFilter\MaskConstants as Mask;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;
use Tests\Laravel\ArrayConfig;
use Tests\Laravel\SpyLogManager;
use Tests\TestConstants;
use Tests\TestHelpers;

#[CoversClass(GdprLogMiddleware::class)]
final class GdprLogMiddlewareTest extends TestCase
{
    use TestHelpers;

    private GdprProcessor $processor;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->processor = new GdprProcessor(
            patterns: [TestConstants::PATTERN_SECRET => Mask::MASK_MASKED],
            fieldPaths: []
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    /**
     * Send one request through the middleware and return the context of both log entries.
     *
     * @param array<string, FieldMaskConfig|string> $fieldPaths
     * @param array<string, callable(mixed): string> $callbacks
     * @return array{request: array<mixed>, response: array<mixed>}
     */
    private function loggedContext(
        Request $request,
        Response $response,
        array $fieldPaths = [],
        array $callbacks = []
    ): array {
        $log = new SpyLogManager();
        Log::swap($log);
        Config::swap(new ArrayConfig(['gdpr' => ['log_error_responses' => true]]));

        $processor = new GdprProcessor(
            GdprProcessor::getDefaultPatterns(),
            $fieldPaths,
            $callbacks
        );
        (new GdprLogMiddleware($processor))->handle($request, static fn(): Response => $response);

        $this->assertSame(
            ['HTTP Request', 'HTTP Response'],
            array_column($log->records, TestConstants::FIELD_MESSAGE)
        );

        return [
            'request' => $log->records[0]['context'],
            'response' => $log->records[1]['context'],
        ];
    }

    public function testBothEntriesHoldTheMaskedUrl(): void
    {
        $request = Request::create(
            'http://app.test/users/' . rawurlencode(TestConstants::EMAIL_JOHN)
            . '?ssn=' . TestConstants::SSN_US
            . '&mail=' . rawurlencode(TestConstants::EMAIL_TEST) . '&page=2'
        );

        $logged = $this->loggedContext($request, new Response('ok'));

        $expected = 'http://app.test/users/' . Mask::MASK_EMAIL
            . '?ssn=' . Mask::MASK_USSSN . '&mail=' . Mask::MASK_EMAIL . '&page=2';
        $this->assertSame($expected, $logged['request']['url']);
        $this->assertSame($expected, $logged['response']['url']);
        $this->assertSame('GET', $logged['response']['method']);
    }

    public function testFieldPathsAndCallbacksApplyToRequestAndResponse(): void
    {
        $request = Request::create(
            'http://app.test/login?token=abc',
            'POST',
            server: ['CONTENT_TYPE' => TestConstants::CONTENT_TYPE_JSON],
            content: (string) json_encode([
                TestConstants::CONTEXT_PASSWORD => 'hunter2',
                'name' => 'jane',
            ])
        );

        $logged = $this->loggedContext(
            $request,
            new Response('ok'),
            [
                'body.password' => FieldMaskConfig::remove(),
                'query.token' => FieldMaskConfig::replace(Mask::MASK_TOKEN),
                'duration_ms' => FieldMaskConfig::replace('n/a'),
            ],
            ['body.name' => strtoupper(...)]
        );

        $this->assertSame(['name' => 'JANE'], $logged['request']['body']);
        $this->assertSame(['token' => Mask::MASK_TOKEN], $logged['request']['query']);
        $url = 'http://app.test/login?token=' . Mask::MASK_TOKEN;
        $this->assertSame($url, $logged['request']['url']);
        $this->assertSame($url, $logged['response']['url']);
        $this->assertSame('n/a', $logged['response']['duration_ms']);
    }

    /**
     * Laravel's input() merges the query into the form fields, which would log a masked query
     * parameter a second time under a path nobody configured.
     */
    public function testFormBodyHoldsOnlyTheFormFieldsWithoutTheCsrfToken(): void
    {
        $request = Request::create(
            'http://app.test/form?token=abc',
            'POST',
            ['_token' => 'csrf-value', 'name' => 'jane'],
            server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded']
        );

        $logged = $this->loggedContext($request, new Response('ok'));

        $this->assertSame(['name' => 'jane'], $logged['request']['body']);
    }

    public function testCredentialHeadersAreNotLogged(): void
    {
        $request = Request::create('http://app.test/', server: [
            'HTTP_PROXY_AUTHORIZATION' => 'Basic Zm9vOmJhcg==',
            'HTTP_X_CSRF_TOKEN' => 'csrf-value',
            'HTTP_X_XSRF_TOKEN' => 'xsrf-value',
        ]);

        $headers = $this->loggedContext($request, new Response('ok'))['request']['headers'];

        $this->assertSame([Mask::MASK_FILTERED], $headers['proxy-authorization']);
        $this->assertSame([Mask::MASK_FILTERED], $headers['x-csrf-token']);
        $this->assertSame([Mask::MASK_FILTERED], $headers['x-xsrf-token']);
    }

    /**
     * PHP turns the array key "123" into an integer, and any client can send such a header.
     */
    public function testAHeaderWithANumericNameDoesNotStopTheRequest(): void
    {
        $request = Request::create('http://app.test/', server: ['HTTP_123' => 'a']);

        $logged = $this->loggedContext($request, new Response('ok', 200, ['456' => 'b']));

        $this->assertSame(['a'], $logged['request']['headers'][123]);
        $this->assertSame(['b'], $logged['response']['response_headers'][456]);
    }

    /**
     * Laravel writes line breaks as they are, so a decoded one would start a forged log line.
     */
    public function testLineBreaksInTheUrlStayEncoded(): void
    {
        $request = Request::create('http://app.test/a%0D%0Afake?q=b%0Afake');

        $logged = $this->loggedContext($request, new Response('ok'));

        $this->assertSame('http://app.test/a%0D%0Afake?q=b%0Afake', $logged['request']['url']);
    }

    public function testAValueAcrossTheLengthLimitIsMaskedBeforeTheBodyIsCut(): void
    {
        $body = str_repeat('x', 984) . ' ' . TestConstants::CC_VISA . ' ' . str_repeat('y', 100);

        $request = Request::create('http://app.test/');
        $logged = $this->loggedContext($request, new Response($body, 500));

        $this->assertSame(
            str_repeat('x', 984) . ' ' . Mask::MASK_CC . ' ' . str_repeat('y', 6) . '...',
            $logged['response']['body']
        );
    }

    public function testCuttingTheBodyKeepsMultibyteCharactersWhole(): void
    {
        $body = str_repeat('x', 999) . 'ää';

        $request = Request::create('http://app.test/');
        $logged = $this->loggedContext($request, new Response($body, 404));

        $this->assertSame(str_repeat('x', 999) . '...', $logged['response']['body']);
    }

    /**
     * The level decides whether a failed request is noticed, so the limits are tested exactly.
     */
    #[TestWith([399, 'info'])]
    #[TestWith([400, 'warning'])]
    #[TestWith([499, 'warning'])]
    #[TestWith([500, 'error'])]
    public function testTheStatusCodeDecidesTheLogLevel(int $status, string $level): void
    {
        $log = new SpyLogManager();
        Log::swap($log);
        Config::swap(new ArrayConfig([]));

        (new GdprLogMiddleware($this->processor))->handle(
            Request::create('http://app.test/'),
            static fn(): Response => new Response('', $status)
        );

        $this->assertSame($level, $log->records[1]['level']);
    }

    public function testMiddlewareCanBeInstantiated(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $this->assertInstanceOf(GdprLogMiddleware::class, $middleware);
    }

    public function testGetRequestBodyReturnsNullForGetRequest(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);
        $request = Request::create(TestConstants::PATH_TEST, 'GET');

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getRequestBody');

        $result = $method->invoke($middleware, $request);

        $this->assertNull($result);
    }

    public function testGetRequestBodyHandlesJsonContent(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $data = ['key' => 'value', TestConstants::CONTEXT_PASSWORD => 'secret'];
        $jsonData = json_encode($data);
        $this->assertIsString($jsonData);
        $request = Request::create(TestConstants::PATH_TEST, 'POST', [], [], [], [], $jsonData);
        $request->headers->set('Content-Type', TestConstants::CONTENT_TYPE_JSON);

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getRequestBody');

        $result = $method->invoke($middleware, $request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('key', $result);
    }

    public function testGetRequestBodyHandlesFormUrlEncoded(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $request = Request::create(TestConstants::PATH_TEST, 'POST', ['field' => 'value']);
        $request->headers->set('Content-Type', 'application/x-www-form-urlencoded');

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getRequestBody');

        $result = $method->invoke($middleware, $request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('field', $result);
    }

    public function testGetRequestBodyHandlesMultipartFormData(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $request = Request::create(
            TestConstants::PATH_TEST,
            'POST',
            ['field' => 'value', '_token' => 'csrf-token']
        );
        $request->headers->set('Content-Type', 'multipart/form-data');

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getRequestBody');

        $result = $method->invoke($middleware, $request);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('field', $result);
        $this->assertArrayNotHasKey('_token', $result); // _token should be excluded
        $this->assertArrayHasKey('files', $result);
    }

    public function testGetRequestBodyReturnsNullForUnsupportedContentType(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $request = Request::create(TestConstants::PATH_TEST, 'POST', []);
        $request->headers->set('Content-Type', 'text/plain');

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getRequestBody');

        $result = $method->invoke($middleware, $request);

        $this->assertNull($result);
    }

    public function testGetResponseBodyReturnsNullForNonContentResponse(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $response = new class {
            // Response without getContent method
        };

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getResponseBody');

        $result = $method->invoke($middleware, $response);

        $this->assertNull($result);
    }

    public function testGetResponseBodyDecodesJsonResponse(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $responseData = ['status' => 'success', 'data' => 'value'];
        $response = new JsonResponse($responseData);

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getResponseBody');

        $result = $method->invoke($middleware, $response);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('status', $result);
        $this->assertSame('success', $result['status']);
    }

    public function testGetResponseBodyHandlesInvalidJson(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $response = new Response('invalid json {', 200);
        $response->headers->set('Content-Type', TestConstants::CONTENT_TYPE_JSON);

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getResponseBody');

        $result = $method->invoke($middleware, $response);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('error', $result);
        $this->assertSame('Invalid JSON response', $result['error']);
    }

    public function testGetResponseBodyTruncatesLongContent(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $longContent = str_repeat('a', 2000);
        $response = new Response($longContent, 200);
        $response->headers->set('Content-Type', 'text/html');

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('getResponseBody');

        $result = $method->invoke($middleware, $response);

        $this->assertIsString($result);
        $this->assertLessThanOrEqual(1003, strlen($result)); // 1000 + '...'
        $this->assertStringEndsWith('...', $result);
    }

    public function testFilterHeadersMasksSensitiveHeaders(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $headers = [
            'content-type' => [TestConstants::CONTENT_TYPE_JSON],
            'authorization' => ['Bearer token123'],
            'x-api-key' => ['secret-key'],
            'cookie' => ['session=abc123'],
            'user-agent' => ['Mozilla/5.0'],
        ];

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('filterHeaders');

        $result = $method->invoke($middleware, $headers);

        $this->assertSame([TestConstants::CONTENT_TYPE_JSON], $result['content-type']);
        $this->assertSame([Mask::MASK_FILTERED], $result['authorization']);
        $this->assertSame([Mask::MASK_FILTERED], $result['x-api-key']);
        $this->assertSame([Mask::MASK_FILTERED], $result['cookie']);
        $this->assertSame(['Mozilla/5.0'], $result['user-agent']);
    }

    public function testFilterHeadersIsCaseInsensitive(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $headers = [
            'Authorization' => ['Bearer token'],
            'X-API-KEY' => ['secret'],
            'COOKIE' => ['session'],
        ];

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('filterHeaders');

        $result = $method->invoke($middleware, $headers);

        $this->assertSame([Mask::MASK_FILTERED], $result['Authorization']);
        $this->assertSame([Mask::MASK_FILTERED], $result['X-API-KEY']);
        $this->assertSame([Mask::MASK_FILTERED], $result['COOKIE']);
    }

    public function testFilterHeadersFiltersAllSensitiveHeaderTypes(): void
    {
        $middleware = new GdprLogMiddleware($this->processor);

        $headers = [
            'set-cookie' => ['cookie-value'],
            'php-auth-user' => ['username'],
            'php-auth-pw' => [TestConstants::CONTEXT_PASSWORD],
            'x-auth-token' => ['token123'],
        ];

        $reflection = new \ReflectionClass($middleware);
        $method = $reflection->getMethod('filterHeaders');

        $result = $method->invoke($middleware, $headers);

        $this->assertSame([Mask::MASK_FILTERED], $result['set-cookie']);
        $this->assertSame([Mask::MASK_FILTERED], $result['php-auth-user']);
        $this->assertSame([Mask::MASK_FILTERED], $result['php-auth-pw']);
        $this->assertSame([Mask::MASK_FILTERED], $result['x-auth-token']);
    }

    /**
     * The service provider puts the same processor on the channels. A hash was hashed again there,
     * so one user had two pseudonyms in the log.
     */
    public function testACallbackRunsOnceWhenTheChannelUsesTheSameProcessor(): void
    {
        $hash = static fn(mixed $value): string => 'h(' . $value . ')';
        $processor = new GdprProcessor([], [], ['body.user_id' => $hash, 'query.token' => $hash]);
        $handler = new TestHandler();
        Log::swap(new Logger('test', [$handler], [$processor]));
        Config::swap(new ArrayConfig([]));

        (new GdprLogMiddleware($processor))->handle(
            Request::create(
                'http://app.test/?token=abc',
                'POST',
                server: ['CONTENT_TYPE' => TestConstants::CONTENT_TYPE_JSON],
                content: '{"' . TestConstants::CONTEXT_USER_ID . '":42}'
            ),
            static fn(): Response => new Response('ok')
        );

        $context = $handler->getRecords()[0]->context;
        $this->assertSame([TestConstants::CONTEXT_USER_ID => 'h(42)'], $context['body']);
        $this->assertSame(['token' => 'h(abc)'], $context['query']);
        $this->assertSame('http://app.test?token=h(abc)', $context['url']);
        $this->assertSame($context['url'], $handler->getRecords()[1]->context['url']);
    }

    #[TestWith([false, 500, false])]
    #[TestWith([null, 500, false])]
    #[TestWith([true, 200, false])]
    #[TestWith([true, 400, true])]
    public function testTheResponseBodyIsLoggedForErrorsWhenEnabled(
        ?bool $setting,
        int $status,
        bool $isLogged
    ): void {
        $log = new SpyLogManager();
        Log::swap($log);
        Config::swap(new ArrayConfig(
            $setting === null ? [] : ['gdpr' => ['log_error_responses' => $setting]]
        ));
        $response = new Response('details', $status);

        $returned = (new GdprLogMiddleware($this->processor))->handle(
            Request::create('http://app.test/'),
            static fn(): Response => $response
        );

        $this->assertSame($response, $returned);
        $this->assertSame($isLogged, array_key_exists('body', $log->records[1]['context']));
    }

    /**
     * Without a known content type the body is masked as text.
     */
    public function testABodyFromAnotherKindOfResponseIsMasked(): void
    {
        $log = new SpyLogManager();
        Log::swap($log);
        Config::swap(new ArrayConfig(['gdpr' => ['log_error_responses' => true]]));
        $response = new class (new HeaderBag()) {
            public function __construct(
                public readonly HeaderBag $headers
            ) {}

            public function getStatusCode(): int
            {
                return 500;
            }

            public function getContent(): string
            {
                return 'a secret';
            }
        };

        (new GdprLogMiddleware($this->processor))->handle(
            Request::create('http://app.test/'),
            static fn(): object => $response
        );

        $this->assertSame('a ' . Mask::MASK_MASKED, $log->records[1]['context']['body']);
    }
}

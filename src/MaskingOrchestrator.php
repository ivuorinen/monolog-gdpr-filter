<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter;

use Error;
use Throwable;
use Ivuorinen\MonologGdprFilter\ArrayAccessor\ArrayAccessorFactory;
use Ivuorinen\MonologGdprFilter\Exceptions\InvalidConfigurationException;

/**
 * Coordinates masking operations across different processors.
 *
 * This class orchestrates the masking workflow:
 * 1. Applies regex patterns to messages
 * 2. Processes field paths in context data
 * 3. Executes custom callbacks
 * 4. Applies data type masking
 *
 * Separated from GdprProcessor to enable use outside Monolog context.
 *
 * @api
 */
final class MaskingOrchestrator
{
    private readonly JsonMasker $jsonMasker;
    private readonly ContextProcessor $contextProcessor;
    private readonly RecursiveProcessor $recursiveProcessor;
    private readonly ArrayAccessorFactory $arrayAccessorFactory;

    /**
     * @var callable(string,mixed,mixed):void|null
     */
    private $auditLogger;

    /**
     * @param array<string,string> $patterns Regex pattern => replacement
     * @param array<string,FieldMaskConfig|string> $fieldPaths Dot-notation path => FieldMaskConfig
     * @param array<string,callable(mixed):string> $customCallbacks Dot-notation path => callback(value): string
     * @param callable(string,mixed,mixed):void|null $auditLogger Optional audit logger callback
     * @param int $maxDepth Maximum recursion depth for nested structures
     * @param array<string,string> $dataTypeMasks Type-based masking: type => mask pattern
     * @param ArrayAccessorFactory|null $arrayAccessorFactory Factory for creating array accessors
     *
     * The parameters are not validated here. Use create() for that.
     */
    public function __construct(
        private readonly array $patterns,
        private readonly array $fieldPaths = [],
        private readonly array $customCallbacks = [],
        ?callable $auditLogger = null,
        int $maxDepth = 100,
        array $dataTypeMasks = [],
        ?ArrayAccessorFactory $arrayAccessorFactory = null
    ) {
        foreach (array_keys($patterns) as $pattern) {
            PatternValidator::reportExponentialPattern((string) $pattern);
        }

        $this->auditLogger = $auditLogger;
        $this->arrayAccessorFactory = $arrayAccessorFactory ?? ArrayAccessorFactory::default();

        // Initialize data type masker
        $dataTypeMasker = new DataTypeMasker($dataTypeMasks, $this->audit(...));

        // Initialize recursive processor for data structure processing
        $this->recursiveProcessor = new RecursiveProcessor(
            $this->regExpMessage(...),
            $dataTypeMasker,
            $this->audit(...),
            $maxDepth,
            $fieldPaths !== [] || $customCallbacks !== []
        );

        // Initialize JSON masker with recursive mask callback
        $this->jsonMasker = new JsonMasker(
            $this->recursiveProcessor->recursiveMask(...),
            $this->audit(...)
        );

        // Initialize context processor for field-level operations
        $this->contextProcessor = new ContextProcessor(
            $fieldPaths,
            $customCallbacks,
            $this->audit(...),
            $this->regExpMessage(...)
        );
    }

    /**
     * Create an orchestrator with validated parameters.
     *
     * @param array<string,string> $patterns Regex pattern => replacement
     * @param array<string,FieldMaskConfig|string> $fieldPaths Dot-notation path => FieldMaskConfig
     * @param array<string,callable(mixed):string> $customCallbacks Dot-notation path => callback
     * @param callable(string,mixed,mixed):void|null $auditLogger Optional audit logger callback
     * @param int $maxDepth Maximum recursion depth for nested structures
     * @param array<string,string> $dataTypeMasks Type-based masking
     * @param ArrayAccessorFactory|null $arrayAccessorFactory Factory for creating array accessors
     *
     * @throws InvalidConfigurationException When any parameter is invalid
     */
    public static function create(
        array $patterns,
        array $fieldPaths = [],
        array $customCallbacks = [],
        ?callable $auditLogger = null,
        int $maxDepth = 100,
        array $dataTypeMasks = [],
        ?ArrayAccessorFactory $arrayAccessorFactory = null
    ): self {
        // Validate all parameters
        InputValidator::validateAll(
            $patterns,
            $fieldPaths,
            $customCallbacks,
            $auditLogger,
            $maxDepth,
            $dataTypeMasks,
            []
        );

        return new self(
            $patterns,
            $fieldPaths,
            $customCallbacks,
            $auditLogger,
            $maxDepth,
            $dataTypeMasks,
            $arrayAccessorFactory
        );
    }

    /**
     * Process data by masking sensitive information.
     *
     * @param string $message The message to mask
     * @param array<string,mixed> $context The context data to mask
     * @return array{message: string, context: array<string,mixed>}
     */
    public function process(string $message, array $context): array
    {
        $maskedMessage = $this->regExpMessage($message);
        $maskedContext = $this->processContext($context);

        return [
            'message' => $maskedMessage,
            'context' => $maskedContext,
        ];
    }

    /**
     * Process context data by masking sensitive information.
     *
     * Flat keys such as "user.email" are masked separately. The path can also lead to "email"
     * inside "user", and a rule that found one of the two would leave the other one as it is.
     *
     * @param array<string,mixed> $context The context data to mask
     * @return array<string,mixed>
     */
    public function processContext(array $context): array
    {
        $flat = array_filter(
            $context,
            static fn(int|string $key): bool => str_contains((string) $key, '.'),
            ARRAY_FILTER_USE_KEY
        );

        if ($flat === []) {
            return $this->maskContext($context);
        }

        $masked = $this->maskContext(array_diff_key($context, $flat)) + $this->maskContext($flat);
        $result = [];

        foreach (array_keys($context) as $key) {
            if (array_key_exists($key, $masked)) {
                $result[$key] = $masked[$key];
            }
        }

        return $result + $masked;
    }

    /**
     * Mask a context in which a path leads to one place only.
     *
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    private function maskContext(array $context): array
    {
        $accessor = $this->arrayAccessorFactory->create($context);
        $processedFields = [];

        if ($this->fieldPaths !== []) {
            $processedFields = array_merge($processedFields, $this->contextProcessor->maskFieldPaths($accessor));
        }

        if ($this->customCallbacks !== []) {
            $processedFields = array_merge(
                $processedFields,
                $this->contextProcessor->processCustomCallbacks($accessor, $processedFields)
            );
        }

        return $this->recursiveProcessor->processContext($accessor->all(), $processedFields);
    }

    /**
     * Mask a string using all regex patterns with JSON support.
     */
    public function regExpMessage(string $message = ''): string
    {
        // Early return for empty messages
        if ($message === '') {
            return $message;
        }

        // Handle JSON strings and regular patterns in a coordinated way.
        //
        // The result is returned as-is. '' and '0' are legitimate masking outcomes:
        // applyPatterns() only adopts a replacement when preg_replace reported a match,
        // so an empty result means a pattern deliberately masked the content away.
        // Restoring the original on those values re-emitted the unmasked message.
        return $this->maskMessageWithJsonSupport($message);
    }

    /**
     * Mask message content, handling both JSON structures and regular patterns.
     */
    private function maskMessageWithJsonSupport(string $message): string
    {
        // Use JsonMasker to process JSON structures
        $result = $this->jsonMasker->processMessage($message);

        // Now apply regular patterns to the entire result
        return $this->applyPatterns($result);
    }

    /**
     * Apply every configured pattern to a string, one pattern at a time.
     *
     * Patterns are applied individually rather than as a single batched
     * preg_replace() so that one failing pattern cannot discard the masking done
     * by all the others.
     *
     * When PCRE gives up on a subject, for example at the backtrack limit, nobody knows what the
     * pattern would have found. The whole subject is then replaced. A pattern that does not
     * compile fails for every subject; it is reported and skipped, so the others still apply.
     *
     * @param array<string, string>|null $patterns Apply only these; null applies all of them
     */
    public function applyPatterns(string $subject, ?array $patterns = null): string
    {
        $result = $subject;

        foreach ($patterns ?? $this->patterns as $regex => $replacement) {
            try {
                /** @psalm-suppress ArgumentTypeCoercion */
                $newResult = preg_replace($regex, $replacement, $result, -1, $count);

                $newResult ??= $this->retryOnMalformedUtf8($regex, $replacement, $result, $count);

                if ($newResult === null) {
                    $this->audit('preg_replace_error', $result, 'Error: ' . preg_last_error_msg());

                    /** @psalm-suppress ArgumentTypeCoercion */
                    if (@preg_match($regex, '') === false) {
                        continue;
                    }

                    return MaskConstants::MASK_REDACTED;
                }

                if ($count > 0) {
                    $result = $newResult;
                }
            } catch (Error $e) {
                $this->audit('regex_error', $regex, $e->getMessage());

                return MaskConstants::MASK_REDACTED;
            }
        }

        return $result;
    }

    /**
     * Retry a failed match against a UTF-8-scrubbed subject.
     *
     * A single malformed byte makes PCRE abort every /u pattern, which would
     * otherwise let the untouched value through unmasked. Scrubbing replaces the
     * invalid bytes so the pattern can still find the sensitive data; masking
     * correctly is worth altering bytes that were not valid text to begin with.
     *
     * @param int $count Set to the number of replacements made on the retry.
     */
    private function retryOnMalformedUtf8(
        string $regex,
        string $replacement,
        string $subject,
        ?int &$count
    ): ?string {
        if (preg_last_error() !== PREG_BAD_UTF8_ERROR) {
            return null;
        }

        $this->audit(
            'malformed_utf8_scrubbed',
            $subject,
            'Retrying masking on scrubbed value'
        );

        /** @psalm-suppress ArgumentTypeCoercion */
        return preg_replace($regex, $replacement, mb_scrub($subject, 'UTF-8'), -1, $count);
    }

    /**
     * Recursively mask all string values in an array using regex patterns.
     *
     * @param array<mixed>|string $data
     * @param int $currentDepth Current recursion depth
     * @return array<mixed>|string
     */
    public function recursiveMask(array|string $data, int $currentDepth = 0): array|string
    {
        return $this->recursiveProcessor->recursiveMask($data, $currentDepth);
    }

    /**
     * Get the context processor for direct access.
     */
    public function getContextProcessor(): ContextProcessor
    {
        return $this->contextProcessor;
    }

    /**
     * Get the recursive processor for direct access.
     */
    public function getRecursiveProcessor(): RecursiveProcessor
    {
        return $this->recursiveProcessor;
    }

    /**
     * Get the array accessor factory.
     */
    public function getArrayAccessorFactory(): ArrayAccessorFactory
    {
        return $this->arrayAccessorFactory;
    }

    /**
     * Set the audit logger callable.
     *
     * Every collaborator reports through audit(), which reads this property on each call. None of
     * them can therefore keep sending original values to a logger that was replaced or removed.
     *
     * @param callable(string,mixed,mixed):void|null $auditLogger
     */
    public function setAuditLogger(?callable $auditLogger): void
    {
        $this->auditLogger = $auditLogger;
    }

    /**
     * Report to the audit logger, if there is one.
     *
     * A failing audit sink must not break the log call that triggered it. The failure goes to
     * PHP's error log with the class name only, because the message may quote the original value.
     *
     * @internal Shared with GdprProcessor
     */
    public function audit(string $path, mixed $original, mixed $masked): void
    {
        if ($this->auditLogger === null) {
            return;
        }

        try {
            ($this->auditLogger)($path, $original, $masked);
        } catch (Throwable $e) {
            error_log('GDPR audit logger failed: ' . $e::class);
        }
    }
}

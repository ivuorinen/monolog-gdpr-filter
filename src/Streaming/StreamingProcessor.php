<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Streaming;

use Ivuorinen\MonologGdprFilter\Exceptions\StreamingOperationFailedException;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;
use Throwable;

/**
 * Streaming processor for handling large log files.
 *
 * Processes logs in chunks to minimize memory usage when
 * dealing with large log files or data streams.
 *
 * @api
 */
final class StreamingProcessor
{
    private const int DEFAULT_CHUNK_SIZE = 1000;

    /**
     * @var callable(string,mixed,mixed):void|null
     */
    private $auditLogger;

    /**
     * @param MaskingOrchestrator $orchestrator The masking orchestrator
     * @param int $chunkSize Number of records to process at once
     */
    public function __construct(
        private readonly MaskingOrchestrator $orchestrator,
        private readonly int $chunkSize = self::DEFAULT_CHUNK_SIZE,
        ?callable $auditLogger = null
    ) {
        $this->auditLogger = $auditLogger;
    }

    /**
     * Process a generator of records.
     *
     * @param iterable<array{message: string, context: array<string,mixed>}> $records
     *
     * @psalm-return \Generator<
     *     int,
     *     array{message: string, context: array<string, mixed>},
     *     mixed,
     *     void
     * >
     */
    public function processStream(iterable $records): \Generator
    {
        $buffer = [];
        $count = 0;

        foreach ($records as $record) {
            $buffer[] = $record;
            $count++;

            if ($count >= $this->chunkSize) {
                foreach ($this->processChunk($buffer) as $item) {
                    yield $item;
                }
                $buffer = [];
                $count = 0;
            }
        }

        // Process remaining records
        if ($buffer !== []) {
            foreach ($this->processChunk($buffer) as $item) {
                yield $item;
            }
        }
    }

    /**
     * Process a file line by line.
     *
     * @param string $filePath Path to the log file
     * @param callable(string):array{message: string, context: array<string,mixed>} $lineParser
     *
     * @psalm-return \Generator<
     *     int,
     *     array{message: string, context: array<string, mixed>},
     *     mixed,
     *     void
     * >
     */
    public function processFile(string $filePath, callable $lineParser): \Generator
    {
        $handle = @fopen($filePath, 'r');
        if ($handle === false) {
            throw StreamingOperationFailedException::cannotOpenInputFile($filePath);
        }

        try {
            yield from $this->processStream($this->parseLines($handle, $lineParser));
        } finally {
            fclose($handle);
        }
    }

    /**
     * Parse the lines of a file one at a time, so that the file never has to fit into memory.
     *
     * @param resource $handle
     * @param callable(string):array{message: string, context: array<string,mixed>} $lineParser
     *
     * @return \Generator<int, array{message: string, context: array<string, mixed>}, mixed, void>
     */
    private function parseLines($handle, callable $lineParser): \Generator
    {
        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line !== '') {
                yield $lineParser($line);
            }
        }
    }

    /**
     * Process and write to an output file.
     *
     * A file with content is overwritten only after all records have been processed. The input is
     * often read while this method runs, so opening the same file for writing first would empty
     * it. The file itself is kept, with its owner and permissions, for a process that has it open.
     *
     * When writing the finished output fails, for example on a full disk, the file is incomplete.
     *
     * @param iterable<array{message: string, context: array<string,mixed>}> $records
     * @param string $outputPath Path to output file; may be the file that $records are read from
     * @param callable(array{message: string, context: array<string,mixed>}):string $formatter
     *
     * @return int Number of records processed
     *
     * @throws StreamingOperationFailedException When the output cannot be opened or written
     *
     * @psalm-return int<0, max>
     */
    public function processToFile(
        iterable $records,
        string $outputPath,
        callable $formatter
    ): int {
        $hasContent = is_file($outputPath) && filesize($outputPath) > 0;
        $handle = $hasContent ? fopen('php://temp', 'w+') : @fopen($outputPath, 'w');
        if ($handle === false) {
            throw StreamingOperationFailedException::cannotOpenOutputFile($outputPath);
        }

        try {
            $count = 0;
            foreach ($this->processStream($records) as $record) {
                $line = $formatter($record) . "\n";
                if (@fwrite($handle, $line) !== strlen($line)) {
                    throw StreamingOperationFailedException::cannotWriteOutputFile($outputPath);
                }
                $count++;
            }

            if ($hasContent) {
                $this->overwrite($outputPath, $handle);
            }

            return $count;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Replace the content of a file with everything that was written to a temporary stream.
     *
     * @param resource $source
     */
    private function overwrite(string $outputPath, $source): void
    {
        $length = ftell($source);
        rewind($source);

        $output = @fopen($outputPath, 'w');
        if ($output === false) {
            throw StreamingOperationFailedException::cannotOpenOutputFile($outputPath);
        }

        try {
            if (@stream_copy_to_stream($source, $output) !== $length) {
                throw StreamingOperationFailedException::cannotWriteOutputFile($outputPath);
            }
        } finally {
            fclose($output);
        }
    }

    /**
     * Process a chunk of records.
     *
     * The audit entry holds the size of the chunk and the number of records that were handed out.
     * They differ when the caller stops early or a record cannot be processed.
     *
     * @param list<array{message: string, context: array<string,mixed>, ...<string, mixed>}> $chunk
     *
     * @psalm-return \Generator<
     *     int,
     *     array{message: string, context: array<string, mixed>},
     *     mixed,
     *     void
     * >
     */
    private function processChunk(array $chunk): \Generator
    {
        $count = 0;

        try {
            foreach ($chunk as $record) {
                $processed = $this->processRecord($record);
                $count++;
                yield $processed;
            }
        } finally {
            if ($this->auditLogger !== null) {
                ($this->auditLogger)('streaming.processed', count($chunk), $count);
            }
        }
    }

    /**
     * Mask one record.
     *
     * Other fields, such as the level and the time, are kept. They are masked as well, because a
     * record may hold personal data in "extra" or any other field.
     *
     * A field rule for "password" applies to the context, to "extra" and to the record itself.
     * Whoever wrote the rule does not want the value in the file, wherever it is.
     *
     * @param array{message: string, context: array<string,mixed>, ...<string, mixed>} $record
     * @return array{message: string, context: array<string,mixed>}
     */
    private function processRecord(array $record): array
    {
        $processed = $this->orchestrator->process($record['message'], $record['context']);
        $other = array_diff_key($record, $processed);

        if (is_array($other['extra'] ?? null)) {
            $other['extra'] = $this->orchestrator->processContext($other['extra']);
        }

        return $other === []
            ? $processed
            : $processed + $this->orchestrator->processContext($other);
    }

    /**
     * Get statistics about a streaming operation.
     *
     * A record counts as masked when processing changes it, and as an error when it cannot be
     * processed at all.
     *
     * @param iterable<array{
     *     message: string,
     *     context: array<string,mixed>,
     *     ...<string, mixed>
     * }> $records
     *
     * @return array<string, int>
     *
     * @psalm-return array{
     *     processed: non-negative-int,
     *     masked: non-negative-int,
     *     errors: non-negative-int
     * }
     */
    public function getStatistics(iterable $records): array
    {
        $stats = ['processed' => 0, 'masked' => 0, 'errors' => 0];

        foreach ($records as $record) {
            $stats['processed']++;

            try {
                // array_replace() keeps the order of the fields in the input
                if (array_replace($record, $this->processRecord($record)) !== $record) {
                    $stats['masked']++;
                }
            } catch (Throwable) {
                $stats['errors']++;
            }
        }

        return $stats;
    }

    /**
     * Set the audit logger.
     *
     * @param callable(string,mixed,mixed):void|null $auditLogger
     */
    public function setAuditLogger(?callable $auditLogger): void
    {
        $this->auditLogger = $auditLogger;
    }

    /**
     * Get the chunk size.
     */
    public function getChunkSize(): int
    {
        return $this->chunkSize;
    }
}

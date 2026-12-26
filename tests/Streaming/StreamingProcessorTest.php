<?php

declare(strict_types=1);

namespace Tests\Streaming;

use Ivuorinen\MonologGdprFilter\Exceptions\StreamingOperationFailedException;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\MaskConstants;
use Ivuorinen\MonologGdprFilter\MaskingOrchestrator;
use Ivuorinen\MonologGdprFilter\Streaming\StreamingProcessor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\TestConstants;
use Tests\TestException;

#[CoversClass(StreamingProcessor::class)]
#[CoversClass(StreamingOperationFailedException::class)]
final class StreamingProcessorTest extends TestCase
{
    private function createOrchestrator(): MaskingOrchestrator
    {
        return new MaskingOrchestrator([
            TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC,
        ]);
    }

    public function testProcessStreamSingleRecord(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 10);

        $records = [
            [
                TestConstants::FIELD_MESSAGE => TestConstants::MESSAGE_TEST_LOWERCASE,
                'context' => [],
            ],
        ];

        $results = iterator_to_array($processor->processStream($records));

        $this->assertCount(1, $results);
        $this->assertSame(
            MaskConstants::MASK_GENERIC . ' message',
            $results[0][TestConstants::FIELD_MESSAGE]
        );
    }

    public function testProcessStreamMultipleRecords(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 10);

        $records = [
            [TestConstants::FIELD_MESSAGE => 'test one', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'test two', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'test three', 'context' => []],
        ];

        $results = iterator_to_array($processor->processStream($records));

        $this->assertSame(
            [
                MaskConstants::MASK_GENERIC . ' one',
                MaskConstants::MASK_GENERIC . ' two',
                MaskConstants::MASK_GENERIC . ' three',
            ],
            array_column($results, TestConstants::FIELD_MESSAGE)
        );
    }

    public function testProcessStreamChunking(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 2);

        $records = [
            [TestConstants::FIELD_MESSAGE => 'test 1', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'test 2', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'test 3', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'test 4', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'test 5', 'context' => []],
        ];

        $results = iterator_to_array($processor->processStream($records));

        $this->assertSame(
            [
                MaskConstants::MASK_GENERIC . ' 1',
                MaskConstants::MASK_GENERIC . ' 2',
                MaskConstants::MASK_GENERIC . ' 3',
                MaskConstants::MASK_GENERIC . ' 4',
                MaskConstants::MASK_GENERIC . ' 5',
            ],
            array_column($results, TestConstants::FIELD_MESSAGE)
        );
    }

    public function testProcessStreamWithContext(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 10);

        $records = [
            [
                TestConstants::FIELD_MESSAGE => TestConstants::FIELD_MESSAGE,
                'context' => ['key' => TestConstants::VALUE_TEST],
            ],
        ];

        $results = iterator_to_array($processor->processStream($records));

        $this->assertSame(
            MaskConstants::MASK_GENERIC . TestConstants::VALUE_SUFFIX,
            $results[0]['context']['key']
        );
    }

    public function testProcessStreamWithGenerator(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 2);

        $generator = (function () {
            yield [TestConstants::FIELD_MESSAGE => 'test a', 'context' => []];
            yield [TestConstants::FIELD_MESSAGE => 'test b', 'context' => []];
            yield [TestConstants::FIELD_MESSAGE => 'test c', 'context' => []];
        })();

        $results = iterator_to_array($processor->processStream($generator));

        $this->assertSame(
            [
                MaskConstants::MASK_GENERIC . ' a',
                MaskConstants::MASK_GENERIC . ' b',
                MaskConstants::MASK_GENERIC . ' c',
            ],
            array_column($results, TestConstants::FIELD_MESSAGE)
        );
    }

    public function testProcessFileWithTempFile(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 2);

        // Create temp file with test data containing 'test' to be masked
        $tempFile = tempnam(sys_get_temp_dir(), 'gdpr_test_');
        $this->assertIsString($tempFile, 'Failed to create temp file');
        file_put_contents($tempFile, "test line 1\ntest line 2\ntest line 3\n");

        try {
            $lineParser = /**
             * @return array{message: string, context: array<string, mixed>}
             */
            fn(string $line): array => [TestConstants::FIELD_MESSAGE => $line, 'context' => []];

            $results = [];
            foreach ($processor->processFile($tempFile, $lineParser) as $result) {
                $results[] = $result;
            }

            $this->assertSame(
                [
                    MaskConstants::MASK_GENERIC . ' line 1',
                    MaskConstants::MASK_GENERIC . ' line 2',
                    MaskConstants::MASK_GENERIC . ' line 3',
                ],
                array_column($results, TestConstants::FIELD_MESSAGE)
            );
        } finally {
            unlink($tempFile);
        }
    }

    public function testProcessFileSkipsEmptyLines(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 10);

        $tempFile = tempnam(sys_get_temp_dir(), 'gdpr_test_');
        $this->assertIsString($tempFile, 'Failed to create temp file');
        file_put_contents($tempFile, "test line 1\n\n\ntest line 2\n");

        try {
            $lineParser = /**
             * @return array{message: string, context: array<string, mixed>}
             */
            fn(string $line): array => [TestConstants::FIELD_MESSAGE => $line, 'context' => []];

            $results = iterator_to_array($processor->processFile($tempFile, $lineParser));

            $this->assertSame(
                [
                    MaskConstants::MASK_GENERIC . ' line 1',
                    MaskConstants::MASK_GENERIC . ' line 2',
                ],
                array_column($results, TestConstants::FIELD_MESSAGE)
            );
        } finally {
            unlink($tempFile);
        }
    }

    public function testProcessFileThrowsOnInvalidPath(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 10);

        $this->expectException(StreamingOperationFailedException::class);
        $this->expectExceptionMessageIsOrContains('Cannot open input file for streaming:');

        iterator_to_array($processor->processFile(
            '/nonexistent/path/file.log', /**
            * @return array{message: string, context: array<string, mixed>}
            */
            fn(string $l): array => [TestConstants::FIELD_MESSAGE => $l, 'context' => []]
        ));
    }

    public function testProcessToFile(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 10);

        $records = [
            [TestConstants::FIELD_MESSAGE => 'test line 1', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'test line 2', 'context' => []],
        ];

        $outputFile = tempnam(sys_get_temp_dir(), 'gdpr_output_');
        $this->assertIsString($outputFile, 'Failed to create temp file');

        try {
            $formatter = fn(array $record): string => $record[TestConstants::FIELD_MESSAGE];
            $count = $processor->processToFile($records, $outputFile, $formatter);

            $this->assertSame(2, $count);

            $this->assertStringEqualsFile(
                $outputFile,
                str_replace('test', MaskConstants::MASK_GENERIC, "test line 1\ntest line 2\n")
            );
        } finally {
            unlink($outputFile);
        }
    }

    public function testProcessToFileThrowsOnInvalidPath(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 10);

        $this->expectException(StreamingOperationFailedException::class);
        $this->expectExceptionMessageIsOrContains('Cannot open output file for streaming:');

        $processor->processToFile([], '/nonexistent/path/output.log', fn(array $r): string => '');
    }

    public function testGetStatistics(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 10);

        $records = [
            [TestConstants::FIELD_MESSAGE => 'test masked', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'no sensitive data', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'another test here', 'context' => []],
        ];

        $stats = $processor->getStatistics($records);

        $this->assertSame(3, $stats['processed']);
        $this->assertSame(2, $stats[TestConstants::DATA_MASKED]);
    }

    public function testGetStatisticsDoesNotTriggerAuditLogger(): void
    {
        $auditCalled = false;
        $auditLogger = function () use (&$auditCalled): void {
            $auditCalled = true;
        };

        $processor = new StreamingProcessor($this->createOrchestrator(), 10, $auditLogger);

        $records = [
            [TestConstants::FIELD_MESSAGE => TestConstants::DATA_TEST_DATA, 'context' => []],
        ];

        $processor->getStatistics($records);

        $this->assertFalse($auditCalled);
    }

    public function testSetAuditLogger(): void
    {
        $logs = [];
        $auditLogger = function (string $path) use (&$logs): void {
            $logs[] = ['path' => $path];
        };

        $processor = new StreamingProcessor($this->createOrchestrator(), 1);
        $processor->setAuditLogger($auditLogger);

        $records = [[TestConstants::FIELD_MESSAGE => 'test', 'context' => []]];
        iterator_to_array($processor->processStream($records));

        $this->assertNotEmpty($logs);
    }

    public function testGetChunkSize(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 500);

        $this->assertSame(500, $processor->getChunkSize());
    }

    public function testDefaultChunkSize(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator());

        $this->assertSame(1000, $processor->getChunkSize());
    }

    public function testLargeDataSet(): void
    {
        $processor = new StreamingProcessor($this->createOrchestrator(), 100);

        $records = [];
        for ($i = 1; $i <= 500; $i++) {
            $records[] = [TestConstants::FIELD_MESSAGE => "test record {$i}", 'context' => []];
        }

        $count = 0;
        foreach ($processor->processStream($records) as $record) {
            $count++;
            $this->assertIsArray($record);
        }

        $this->assertSame(500, $count);
    }

    /**
     * @return \Generator<int, array{message: string, context: array<string, mixed>}>
     */
    private function readLines(string $path): \Generator
    {
        foreach (new \SplFileObject($path) as $line) {
            if (is_string($line) && $line !== '') {
                yield [TestConstants::FIELD_MESSAGE => rtrim($line, "\n"), 'context' => []];
            }
        }
    }

    /**
     * Opening the output first used to empty the log before it was read.
     */
    public function testAFileCanBeMaskedInPlace(): void
    {
        $directory = sys_get_temp_dir() . '/gdpr-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = $directory . '/app.log';
        file_put_contents($file, "a test\nb test\nc\n");
        chmod($file, 0o640);
        $inode = fileinode($file);

        try {
            $count = new StreamingProcessor($this->createOrchestrator(), 1)->processToFile(
                $this->readLines($file),
                $file,
                static fn(array $record): string => $record[TestConstants::FIELD_MESSAGE]
            );
            clearstatcache();

            $mask = MaskConstants::MASK_GENERIC;
            $this->assertSame(3, $count);
            $this->assertSame("a {$mask}\nb {$mask}\nc\n", file_get_contents($file));
            $this->assertSame(0o640, (int) fileperms($file) & 0o777);
            // A process that has the log open would go on writing to a replaced file
            $this->assertSame($inode, fileinode($file));
            $this->assertSame(['.', '..', 'app.log'], scandir($directory));
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function testTheOldFileSurvivesAFailure(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'gdpr');
        file_put_contents($file, "keep me\n");

        try {
            new StreamingProcessor($this->createOrchestrator())->processToFile(
                $this->readLines($file),
                $file,
                static fn(): never => throw new TestException('formatter failed')
            );
            $this->fail('The exception must reach the caller');
        } catch (TestException $e) {
            $this->assertSame('formatter failed', $e->getMessage());
            $this->assertSame("keep me\n", file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function testAFullDiskIsReported(): void
    {
        if (!is_writable('/dev/full')) {
            $this->markTestSkipped('Needs /dev/full');
        }

        $this->expectException(StreamingOperationFailedException::class);
        $this->expectExceptionMessageIsOrContains('Cannot write output file');

        new StreamingProcessor($this->createOrchestrator())->processToFile(
            [[TestConstants::FIELD_MESSAGE => 'x', 'context' => []]],
            '/dev/full',
            static fn(array $record): string => $record[TestConstants::FIELD_MESSAGE]
        );
    }

    #[TestWith(['gdpr://locked', 'Cannot open output file'])]
    #[TestWith(['gdpr://full', 'Cannot write output file'])]
    public function testAFileThatCannotBeReplacedIsReported(string $file, string $message): void
    {
        stream_wrapper_register('gdpr', UnwritableFile::class);

        try {
            $this->expectException(StreamingOperationFailedException::class);
            $this->expectExceptionMessageIsOrContains($message);

            new StreamingProcessor($this->createOrchestrator())->processToFile(
                [[TestConstants::FIELD_MESSAGE => 'x', 'context' => []]],
                $file,
                static fn(array $record): string => $record[TestConstants::FIELD_MESSAGE]
            );
        } finally {
            stream_wrapper_unregister('gdpr');
        }
    }

    public function testOtherFieldsAreKeptAndMasked(): void
    {
        $record = [
            'level' => 'ERROR',
            TestConstants::FIELD_MESSAGE => 'clean',
            'context' => [],
            'extra' => ['url' => TestConstants::PATH_TEST],
        ];

        $results = iterator_to_array(
            new StreamingProcessor($this->createOrchestrator())->processStream([$record])
        );

        $this->assertEquals(
            [['extra' => ['url' => '/' . MaskConstants::MASK_GENERIC]] + $record],
            $results
        );
    }

    /**
     * These fields used to be dropped, so a rule that names a value must also remove it here.
     */
    public function testFieldRulesApplyToEveryPartOfARecord(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [],
            [
                TestConstants::CONTEXT_PASSWORD => FieldMaskConfig::remove(),
                'extra.name' => FieldMaskConfig::replace('[NAME]'),
            ],
            ['token' => static fn(): string => '[TOKEN]']
        );
        $secrets = [TestConstants::CONTEXT_PASSWORD => 'hunter2', 'token' => 'abc'];

        $results = iterator_to_array(new StreamingProcessor($orchestrator)->processStream([
            [TestConstants::FIELD_MESSAGE => 'x', 'context' => $secrets]
            + $secrets
            + ['extra' => $secrets + ['name' => 'Jane']],
        ]));

        $this->assertEquals(
            [[
                TestConstants::FIELD_MESSAGE => 'x',
                'context' => ['token' => '[TOKEN]'],
                'token' => '[TOKEN]',
                'extra' => ['token' => '[TOKEN]', 'name' => '[NAME]'],
            ]],
            $results
        );
    }

    public function testStatisticsCountOnlyRealChangesAndErrors(): void
    {
        $orchestrator = new MaskingOrchestrator(
            [TestConstants::PATTERN_TEST => MaskConstants::MASK_GENERIC]
        );

        $statistics = new StreamingProcessor($orchestrator)->getStatistics([
            ['level' => 'INFO', TestConstants::FIELD_MESSAGE => 'clean', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'a test', 'context' => []],
            [TestConstants::FIELD_MESSAGE => 'x', 'context' => 'broken'],
        ]);

        $this->assertSame(
            ['processed' => 3, TestConstants::DATA_MASKED => 1, 'errors' => 1],
            $statistics
        );
    }

    public function testEachChunkIsAuditedOnce(): void
    {
        $calls = [];
        $processor = new StreamingProcessor(
            $this->createOrchestrator(),
            2,
            function (string $path, mixed $read, mixed $written) use (&$calls): void {
                $calls[] = [$path, $read, $written];
            }
        );

        $record = [TestConstants::FIELD_MESSAGE => 'x', 'context' => []];
        iterator_to_array($processor->processStream([$record, $record, $record]), false);

        $this->assertSame(
            [['streaming.processed', 2, 2], ['streaming.processed', 1, 1]],
            $calls
        );
    }

    public function testAnUnfinishedChunkIsAuditedWithTheNumberOfMaskedRecords(): void
    {
        $calls = [];
        $processor = new StreamingProcessor(
            $this->createOrchestrator(),
            3,
            function (string $path, mixed $read, mixed $written) use (&$calls): void {
                $calls[] = [$path, $read, $written];
            }
        );
        $record = [TestConstants::FIELD_MESSAGE => 'x', 'context' => []];

        $stream = $processor->processStream([$record, $record, $record]);
        $stream->current();
        unset($stream);

        $this->assertSame([['streaming.processed', 1, 1]], $calls);
    }

    public function testARecordThatCannotBeProcessedIsMissingInTheAuditEntry(): void
    {
        $calls = [];
        $processor = new StreamingProcessor(
            $this->createOrchestrator(),
            3,
            function (string $path, mixed $read, mixed $written) use (&$calls): void {
                $calls[] = [$path, $read, $written];
            }
        );
        $good = [TestConstants::FIELD_MESSAGE => 'x', 'context' => []];
        $broken = [TestConstants::FIELD_MESSAGE => [], 'context' => []];

        try {
            iterator_to_array($processor->processStream([$good, $broken, $good]), false);
            $this->fail('The record has no message');
        } catch (\TypeError) {
            $this->assertSame([['streaming.processed', 2, 1]], $calls);
        }
    }

    /**
     * Neither the records nor an error of the input may depend on the audit logger.
     */
    public function testAFailingAuditLoggerDoesNotStopTheStream(): void
    {
        $calls = [];
        $processor = new StreamingProcessor(
            $this->createOrchestrator(),
            2,
            function (string $path, mixed $read, mixed $written) use (&$calls): void {
                $calls[] = [$path, $read, $written];

                throw new TestException('secret');
            }
        );
        $input = (static function (): \Generator {
            for ($number = 0; $number < 3; $number++) {
                yield [TestConstants::FIELD_MESSAGE => 'x', 'context' => []];
            }

            throw new \DomainException('input');
        })();
        $file = (string) tempnam(sys_get_temp_dir(), 'gdpr');
        $setting = (string) ini_set('error_log', $file);
        $count = 0;

        try {
            foreach ($processor->processStream($input) as $record) {
                $count += count([$record]);
            }

            $this->fail('The input is broken');
        } catch (\DomainException) {
            $reported = (string) file_get_contents($file);
        } finally {
            ini_set('error_log', $setting);
            unlink($file);
        }

        $this->assertSame(3, $count);
        $this->assertSame(
            [['streaming.processed', 2, 2], ['streaming.processed', 1, 1]],
            $calls
        );
        $this->assertSame(
            2,
            substr_count($reported, 'GDPR audit logger failed: ' . TestException::class)
        );
        $this->assertStringNotContainsString('secret', $reported);
    }

    /**
     * The first result came out only after a whole chunk had been read.
     */
    public function testARecordIsHandedOutBeforeTheNextOneIsRead(): void
    {
        $read = new \ArrayObject();
        $records = (static function () use ($read): \Generator {
            foreach (range(1, 5) as $number) {
                $read->append($number);
                yield [TestConstants::FIELD_MESSAGE => 'x', 'context' => []];
            }
        })();

        $stream = (new StreamingProcessor($this->createOrchestrator(), 3))->processStream($records);
        $stream->current();
        $this->assertCount(1, $read);
        $stream->next();
        $this->assertCount(2, $read);
    }
}

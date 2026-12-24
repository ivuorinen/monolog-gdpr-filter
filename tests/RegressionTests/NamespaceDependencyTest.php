<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The core pipeline must not need the parts that are built on top of it.
 *
 * GdprProcessor once used the audit logger factory, which uses the core, so neither could change
 * alone. The test reads import statements only and does not see a class name written in full.
 */
#[CoversNothing]
final class NamespaceDependencyTest extends TestCase
{
    private const array ALLOWED = ['ArrayAccessor', 'Contracts', 'Exceptions'];

    public function testTheCoreImportsNoneOfThePartsAroundIt(): void
    {
        $files = glob(__DIR__ . '/../../src/*.php');
        $this->assertNotEmpty($files);

        $forbidden = [];
        foreach ($files as $file) {
            preg_match_all(
                '/^use Ivuorinen\\\\MonologGdprFilter\\\\(\w+)\\\\/m',
                (string) file_get_contents($file),
                $matches
            );

            foreach (array_diff($matches[1], self::ALLOWED) as $namespace) {
                $forbidden[] = basename($file) . ' uses ' . $namespace;
            }
        }

        $this->assertSame([], $forbidden);
    }
}

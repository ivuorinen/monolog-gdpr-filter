<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use Ivuorinen\MonologGdprFilter\GdprProcessor;
use Ivuorinen\MonologGdprFilter\Laravel\Facades\Gdpr;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks the PHP examples in the documentation without running them.
 *
 * Many examples used classes, methods and arguments that never existed, and nothing noticed.
 * They must not be executed, because some of them name live services.
 */
#[CoversNothing]
final class DocumentationTest extends TestCase
{
    /**
     * An example may be a file, or a part of an array, of a class or of a method chain.
     */
    private const array SHAPES = ['%s', 'return [%s];', 'class Example { %s }', '$example%s;'];

    private const string LIBRARY = 'Ivuorinen\\MonologGdprFilter\\';

    /**
     * @return \Generator<string, array{string}>
     */
    public static function exampleProvider(): \Generator
    {
        $root = dirname(__DIR__, 2);
        // Not one pattern with braces, because Alpine Linux does not support GLOB_BRACE
        $files = array_merge(
            (array) glob($root . '/*.md'),
            (array) glob($root . '/docs/*.md'),
            (array) glob($root . '/examples/*.md')
        );

        foreach ($files as $file) {
            $file = (string) $file;
            $text = (string) file_get_contents($file);
            preg_match_all('/^ *```php\n(.*?)^ *```$/ms', $text, $blocks);

            foreach ($blocks[1] as $number => $code) {
                yield basename($file) . ' #' . ($number + 1) => [$code];
            }
        }
    }

    #[DataProvider('exampleProvider')]
    public function testExampleIsValidPhp(string $code): void
    {
        $code = (string) preg_replace('/^\s*<\?php\s*/', '', $code);
        $matching = array_filter(
            self::SHAPES,
            static fn(string $shape): bool => self::isValid(sprintf($shape, $code))
        );

        $this->assertNotSame([], $matching, 'Syntax error in: ' . $code);
    }

    private static function isValid(string $code): bool
    {
        try {
            return token_get_all('<?php ' . $code, TOKEN_PARSE) !== [];
        } catch (\ParseError) {
            return false;
        }
    }

    #[DataProvider('exampleProvider')]
    public function testExampleUsesOnlyWhatExists(string $code): void
    {
        $name = preg_quote(self::LIBRARY, '/') . '[\w\\\\]+';
        preg_match_all('/(?<!namespace )\\\\?(' . $name . ')/', $code, $classes);
        $missing = [];

        foreach (array_unique($classes[1]) as $class) {
            if (!class_exists($class) && !interface_exists($class)) {
                $missing[] = $class;
                continue;
            }

            $short = substr($class, (int) strrpos($class, '\\') + 1);
            preg_match_all('/(?<![\w\\\\$])' . $short . '::(\w+)\(/', $code, $methods);

            // The facade passes its calls on to the processor
            $target = $class === Gdpr::class ? GdprProcessor::class : $class;

            foreach (array_unique($methods[1]) as $method) {
                if (!method_exists($target, $method)) {
                    $missing[] = $class . '::' . $method . '()';
                }
            }
        }

        $this->assertSame([], $missing);
    }
}

<?php

declare(strict_types=1);

namespace Tests\RegressionTests;

use Ivuorinen\MonologGdprFilter\Laravel\Facades\Gdpr;
use Ivuorinen\MonologGdprFilter\Laravel\GdprServiceProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Checks on what composer.json installs into the applications that use this library.
 *
 * The manifest is not code, so no other test notices when an entry there breaks a consumer.
 */
#[CoversNothing]
final class PackageManifestTest extends TestCase
{
    /**
     * Composer loads "autoload.files" in every consuming application, in dependency order.
     *
     * The stubs define app(), config() and env() when they do not exist yet. Loaded before
     * Laravel's own helpers they win, and then app() returns null in the whole application.
     */
    public function testHelperStubsAreNotLoadedInConsumingApplications(): void
    {
        $this->assertArrayNotHasKey('files', $this->manifest()['autoload']);
    }

    /**
     * Without this entry the configuration, the commands and the facade do not exist in an
     * application, although the documentation describes them.
     */
    public function testLaravelFindsTheServiceProviderAndTheFacade(): void
    {
        $this->assertSame(
            ['aliases' => ['Gdpr' => Gdpr::class], 'providers' => [GdprServiceProvider::class]],
            $this->manifest()['extra']['laravel']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertIsArray($manifest);

        return $manifest;
    }
}

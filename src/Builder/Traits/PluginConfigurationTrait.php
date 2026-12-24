<?php

declare(strict_types=1);

namespace Ivuorinen\MonologGdprFilter\Builder\Traits;

use Ivuorinen\MonologGdprFilter\Builder\GdprProcessorBuilder;
use Ivuorinen\MonologGdprFilter\Contracts\MaskingPluginInterface;
use Ivuorinen\MonologGdprFilter\FieldMaskConfig;
use Ivuorinen\MonologGdprFilter\Plugins\AbstractMaskingPlugin;
use ReflectionMethod;

/**
 * Provides plugin configuration methods for GdprProcessorBuilder.
 *
 * Handles registration and management of masking plugins that can extend
 * the processor's functionality with custom patterns and field paths.
 */
trait PluginConfigurationTrait
{
    /**
     * @var list<MaskingPluginInterface>
     */
    private array $plugins = [];

    /**
     * Register a masking plugin.
     */
    public function addPlugin(MaskingPluginInterface $plugin): GdprProcessorBuilder
    {
        $this->plugins[] = $plugin;
        return $this;
    }

    /**
     * Register multiple masking plugins.
     *
     * @param list<MaskingPluginInterface> $plugins
     */
    public function addPlugins(array $plugins): GdprProcessorBuilder
    {
        foreach ($plugins as $plugin) {
            $this->plugins[] = $plugin;
        }
        return $this;
    }

    /**
     * Get registered plugins.
     *
     * @return list<MaskingPluginInterface>
     */
    public function getPlugins(): array
    {
        return $this->plugins;
    }

    /**
     * Apply plugin patterns and field paths to the builder configuration.
     *
     * The plugin that runs last wins, except that no plugin replaces a field rule with a weaker
     * one. An explicit removal could otherwise turn into a pattern that finds nothing.
     */
    private function applyPluginConfigurations(): void
    {
        // Sort plugins by priority before applying
        usort($this->plugins, fn($a, $b): int => $a->getPriority() <=> $b->getPriority());

        foreach ($this->plugins as $plugin) {
            $this->patterns = array_merge($this->patterns, $plugin->getPatterns());

            foreach ($plugin->getFieldPaths() as $path => $rule) {
                $current = $this->fieldPaths[$path] ?? null;

                if ($current === null || self::strength($rule) >= self::strength($current)) {
                    $this->fieldPaths[$path] = $rule;
                }
            }
        }
    }

    /**
     * Rank a field rule by what it can leave of a value.
     *
     * A removal leaves nothing, a replacement leaves the path, and a pattern leaves whatever it
     * does not match.
     */
    private static function strength(FieldMaskConfig|string $rule): int
    {
        if (is_string($rule)) {
            return 1;
        }

        return match ($rule->type) {
            FieldMaskConfig::REMOVE => 2,
            FieldMaskConfig::REPLACE => 1,
            default => 0,
        };
    }

    /**
     * Find the plugins that do some of their work in hooks.
     *
     * @return list<string> Plugin names
     */
    private function pluginsWithHooks(): array
    {
        $hooks = [
            'preProcessContext',
            'postProcessContext',
            'preProcessMessage',
            'postProcessMessage',
        ];
        $names = [];

        foreach ($this->plugins as $plugin) {
            $isOverridden = static fn(string $hook): bool => self::overrides($plugin, $hook);

            if (array_any($hooks, $isOverridden)) {
                $names[] = $plugin->getName();
            }
        }

        return $names;
    }

    private static function overrides(MaskingPluginInterface $plugin, string $method): bool
    {
        $declaringClass = new ReflectionMethod($plugin, $method)->getDeclaringClass()->getName();

        return $declaringClass !== AbstractMaskingPlugin::class;
    }
}

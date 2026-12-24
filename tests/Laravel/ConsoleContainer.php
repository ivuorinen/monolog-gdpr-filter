<?php

declare(strict_types=1);

namespace Tests\Laravel;

use Illuminate\Container\Container;

/**
 * A container with the one application method that Illuminate's Command calls on it.
 *
 * @api
 */
final class ConsoleContainer extends Container
{
    public function runningUnitTests(): bool
    {
        return true;
    }
}

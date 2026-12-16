<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Bootstrap;

use Library\Configuration\Options\AppOptions;

/** A test fixture whose sole dependency must be resolved by constructor autowiring. */
final readonly class AppOptionsConsumer
{
    /** Expose the injected instance for an identity check. */
    public function __construct(public AppOptions $options)
    {
    }
}

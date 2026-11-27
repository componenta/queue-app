<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Closure;

/** Register release of a resource owned by this message; registration grants no close authority. */
interface MessageCleanupInterface
{
    /** @param Closure():void $cleanup */
    public function defer(Closure $cleanup): void;
}

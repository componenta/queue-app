<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Internal;

use Closure;
use Componenta\Queue\App\MessageCleanupInterface;

/** @internal A restricted registration capability injected into one message container. */
final readonly class CleanupRegistration implements MessageCleanupInterface
{
    public function __construct(private CleanupStack $stack)
    {
    }

    #[\Override]
    public function defer(Closure $cleanup): void
    {
        $this->stack->register($cleanup);
    }
}

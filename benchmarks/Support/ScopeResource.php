<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Benchmarks\Support;

use Componenta\Queue\App\MessageCleanupInterface;

final class ScopeResource
{
    public int $sequence;

    public function __construct(MessageCleanupInterface $cleanup, ScopeStats $stats)
    {
        $this->sequence = ++$stats->constructed;
        $cleanup->defer(static function () use ($stats): void {
            ++$stats->cleaned;
        });
    }
}

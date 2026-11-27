<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Benchmarks\Support;

final class ScopeStats
{
    public int $constructed = 0;
    public int $handled = 0;
    public int $cleaned = 0;
}

<?php

declare(strict_types=1);

namespace Componenta\Queue\Ecosystem\Tests;

final readonly class BusinessCommand
{
    public function __construct(public string $value)
    {
    }
}

<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Build;

use Componenta\Config\ContainerValue;
use Componenta\Queue\App\Internal\SourceHandlers;

final class HandlersBuilderFactory
{
    public function __invoke(ContainerValue $container): HandlersBuilder
    {
        return new HandlersBuilder(SourceHandlers::fromContainer($container));
    }
}

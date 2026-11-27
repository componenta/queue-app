<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Componenta\Config\ContainerValue;
use Componenta\Config\DependencyDefinitions;
use InvalidArgumentException;

final class ScopedMessageHandlerFactory
{
    public function __invoke(ContainerValue $container): ScopedMessageHandler
    {
        $dependencies = $container->config->get(ConfigKey::MESSAGE_DEPENDENCIES, new DependencyDefinitions([]));
        if (!$dependencies instanceof DependencyDefinitions) {
            throw new InvalidArgumentException('Queue message dependencies must be a DependencyDefinitions value.');
        }
        return new ScopedMessageHandler($container->get(HandlerMap::class, HandlerMap::class), $container->config, $dependencies);
    }
}

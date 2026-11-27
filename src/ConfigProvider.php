<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Componenta\App\ConfigKey as AppKey;
use Componenta\Config\ConfigProvider as BaseConfigProvider;
use Componenta\Queue\App\Build\HandlersBuilder;
use Componenta\Queue\App\Build\HandlersBuilderFactory;
use Componenta\Queue\MessageCodecInterface;
use Componenta\Queue\MessageHandlerInterface;

final class ConfigProvider extends BaseConfigProvider
{
    /** @return array<string,class-string> */
    #[\Override]
    protected function getFactories(): array
    {
        return [
            HandlerMap::class => HandlerMapFactory::class,
            HandlersBuilder::class => HandlersBuilderFactory::class,
            ScopedMessageHandler::class => ScopedMessageHandlerFactory::class,
            MessageCodecInterface::class => MessageCodecFactory::class,
        ];
    }

    /** @return array<string,class-string> */
    #[\Override]
    protected function getAliases(): array
    {
        return [MessageHandlerInterface::class => ScopedMessageHandler::class];
    }

    /** @return array<string,list<class-string>> */
    #[\Override]
    protected function getConfig(): array
    {
        return [AppKey::BUILDERS => [HandlersBuilder::class]];
    }
}

<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Componenta\App\Build\PreparedBuild;
use Componenta\App\ConfigKey as AppKey;
use Componenta\Config\ContainerValue;
use Componenta\Queue\App\Internal\MapPayload;
use Componenta\Queue\App\Internal\Settings;
use Componenta\Queue\App\Internal\SourceHandlers;

final class HandlerMapFactory
{
    public function __invoke(ContainerValue $container): HandlerMap
    {
        $settings = new Settings($container->config);
        if ($container->has(AppKey::PREPARED_BUILD)) {
            $payload = $container->get(AppKey::PREPARED_BUILD, PreparedBuild::class)->read(ConfigKey::HANDLERS_ARTIFACT);
            $map = MapPayload::decode($payload, $settings);
            if ($map !== null) {
                return $map;
            }
        }
        return SourceHandlers::fromContainer($container, $settings)->map();
    }
}

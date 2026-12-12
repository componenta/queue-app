<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Componenta\App\Build\PreparedBuild;
use Componenta\App\ConfigKey as AppKey;
use Componenta\Config\ContainerValue;
use Componenta\Queue\App\Internal\MapPayload;
use Componenta\Queue\App\Internal\Settings;
use Componenta\Queue\App\Internal\SourceHandlers;
use RuntimeException;

final class HandlerMapFactory
{
    public function __invoke(ContainerValue $container): HandlerMap
    {
        $settings = new Settings($container->config);
        if ($container->has(AppKey::PREPARED_BUILD)) {
            $prepared = $container->service(AppKey::PREPARED_BUILD, PreparedBuild::class);
            $map = MapPayload::decode($prepared->read(ConfigKey::HANDLERS_ARTIFACT), $settings);
            if ($map !== null) {
                return $map;
            }
            if ($prepared->isRequired(ConfigKey::HANDLERS_ARTIFACT)) {
                throw new RuntimeException(sprintf(
                    'Required build artifact "%s" has an incompatible queue handler map.',
                    ConfigKey::HANDLERS_ARTIFACT,
                ));
            }
        }
        return SourceHandlers::fromContainer($container, $settings)->map();
    }
}

<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Internal;

use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\HandlerMap;
use InvalidArgumentException;

/** @internal The artifact contains only validated stable descriptions. */
final class MapPayload
{
    /** @return array{configuration:string,handlers:list<array{type:string,schemaVersion:int,serviceId:string}>} */
    public static function encode(HandlerMap $map, Settings $settings): array
    {
        $descriptions = [];
        foreach ($map->bindings as $binding) {
            $descriptions[] = ['type' => $binding->type->name, 'schemaVersion' => $binding->type->schemaVersion, 'serviceId' => $binding->serviceId];
        }
        return ['configuration' => $settings->fingerprint, 'handlers' => $descriptions];
    }

    /** @param array<array-key,mixed>|null $payload */
    public static function decode(?array $payload, Settings $settings): ?HandlerMap
    {
        if ($payload === null || array_keys($payload) !== ['configuration', 'handlers'] || $payload['configuration'] !== $settings->fingerprint
            || !is_array($payload['handlers']) || !array_is_list($payload['handlers'])) {
            return null;
        }
        $bindings = [];
        try {
            foreach ($payload['handlers'] as $entry) {
                if (!is_array($entry) || array_keys($entry) !== ['type', 'schemaVersion', 'serviceId']
                    || !is_string($entry['type']) || !is_int($entry['schemaVersion']) || !is_string($entry['serviceId'])) {
                    return null;
                }
                $bindings[] = new HandlerBinding($entry['type'], $entry['schemaVersion'], $entry['serviceId']);
            }
            if ((!$settings->discover && count($bindings) !== count($settings->explicit->bindings))
                || count($bindings) < count($settings->explicit->bindings)) {
                return null;
            }
            foreach ($settings->explicit->bindings as $index => $expected) {
                $actual = $bindings[$index];
                if ($actual->type->name !== $expected->type->name || $actual->type->schemaVersion !== $expected->type->schemaVersion || $actual->serviceId !== $expected->serviceId) {
                    return null;
                }
            }
            return new HandlerMap($bindings);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private function __construct()
    {
    }
}

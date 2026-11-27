<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Internal;

use Componenta\Config\Config;
use Componenta\Queue\App\ConfigKey;
use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\HandlerMap;
use InvalidArgumentException;

/** @internal Validated registration settings, independent of live handlers and transports. */
final readonly class Settings
{
    public HandlerMap $explicit;
    public bool $discover;
    public string $fingerprint;

    public function __construct(Config $config)
    {
        $bindings = $config->get(ConfigKey::HANDLERS, []);
        $discover = $config->get(ConfigKey::DISCOVER_HANDLERS, false);
        if (!is_array($bindings) || !array_is_list($bindings) || !is_bool($discover)) {
            throw new InvalidArgumentException('Queue handlers must be a list and handler discovery must be boolean.');
        }
        $items = [];
        $descriptions = [];
        foreach ($bindings as $binding) {
            if (!$binding instanceof HandlerBinding) {
                throw new InvalidArgumentException('Queue handlers must contain HandlerBinding values.');
            }
            $items[] = $binding;
            $descriptions[] = [$binding->type->name, $binding->type->schemaVersion, $binding->serviceId];
        }
        $this->explicit = new HandlerMap($items);
        $this->discover = $discover;
        $this->fingerprint = hash('sha256', json_encode([$discover, $descriptions], JSON_THROW_ON_ERROR));
    }
}

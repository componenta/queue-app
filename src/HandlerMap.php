<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\MessageType;
use InvalidArgumentException;

/** Immutable routing descriptions; constructing a map never resolves a handler. */
final readonly class HandlerMap
{
    /** @var list<HandlerBinding> */
    public array $bindings;

    /** @var array<string,string> */
    private array $services;

    /** @param iterable<mixed> $bindings Values are validated before the routing snapshot is retained. */
    public function __construct(iterable $bindings)
    {
        $items = [];
        $services = [];
        foreach ($bindings as $binding) {
            if (!$binding instanceof HandlerBinding) {
                throw new InvalidArgumentException('Queue handler registrations must be HandlerBinding values.');
            }
            $key = self::key($binding->type);
            if (isset($services[$key])) {
                throw new InvalidArgumentException('Duplicate queue handler alias and schema: ' . $binding->type->name . '@' . $binding->type->schemaVersion);
            }
            $services[$key] = $binding->serviceId;
            $items[] = $binding;
        }
        $this->bindings = $items;
        $this->services = $services;
    }

    public function handlerFor(MessageType $type): string
    {
        return $this->services[self::key($type)]
            ?? throw new PermanentMessageException('No queue handler is registered for ' . $type->name . '@' . $type->schemaVersion . '.');
    }

    private static function key(MessageType $type): string
    {
        return $type->name . "\0" . $type->schemaVersion;
    }
}

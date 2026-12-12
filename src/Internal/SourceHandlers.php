<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Internal;

use Componenta\App\ConfigKey as AppKey;
use Componenta\ClassFinder\ClassIteratorInterface;
use Componenta\Config\ContainerValue;
use Componenta\Queue\App\AsQueueHandler;
use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\HandlerMap;
use Componenta\Queue\MessageHandlerInterface;
use InvalidArgumentException;

/** @internal Traverses source only when map() is explicitly requested. */
final readonly class SourceHandlers
{
    public function __construct(public Settings $settings, private ?ClassIteratorInterface $classes)
    {
    }

    public static function fromContainer(ContainerValue $container, ?Settings $settings = null): self
    {
        $settings ??= new Settings($container->config);
        if ($settings->discover && !$container->has(AppKey::DISCOVERY_SOURCE)) {
            throw new InvalidArgumentException('Queue handler discovery requires an App discovery definition.');
        }
        return new self($settings, $settings->discover ? $container->service(AppKey::DISCOVERY_SOURCE, ClassIteratorInterface::class) : null);
    }

    public function map(): HandlerMap
    {
        $bindings = $this->settings->explicit->bindings;
        if ($this->classes !== null) {
            foreach ($this->classes as $class) {
                if (!$class->isConcrete) {
                    continue;
                }
                $reflection = $class->reflector;
                foreach ($reflection->getAttributes(AsQueueHandler::class) as $attribute) {
                    if (!$reflection->implementsInterface(MessageHandlerInterface::class)) {
                        throw new InvalidArgumentException('A discovered queue handler must implement MessageHandlerInterface: ' . $class->fullyQualifiedName);
                    }
                    $registration = $attribute->newInstance();
                    $bindings[] = new HandlerBinding($registration->type->name, $registration->type->schemaVersion, $class->fullyQualifiedName);
                }
            }
        }
        return new HandlerMap($bindings);
    }
}

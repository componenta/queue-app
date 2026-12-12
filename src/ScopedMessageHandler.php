<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Componenta\Config\Config;
use Componenta\Config\ConfigKey;
use Componenta\Config\DependencyDefinitions;
use Componenta\DI\ContainerFactory;
use Componenta\DI\Definition\InvokableDefinition;
use Componenta\Queue\App\Exception\ScopeCleanupException;
use Componenta\Queue\App\Internal\CleanupRegistration;
use Componenta\Queue\App\Internal\CleanupStack;
use Componenta\Queue\Message;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\ProcessingContext;
use InvalidArgumentException;
use ReflectionClass;
use Throwable;

/** Creates one DI lifetime per message and completes its owned cleanup before returning. */
final readonly class ScopedMessageHandler implements MessageHandlerInterface
{
    public function __construct(private HandlerMap $handlers, private Config $config, private DependencyDefinitions $dependencies)
    {
    }

    #[\Override]
    public function handle(Message $message, ProcessingContext $context): void
    {
        $handlerId = $this->handlers->handlerFor($message->type);
        $cleanup = new CleanupStack();
        $handlerFailure = null;
        try {
            $definitions = [];
            foreach ($this->dependencies->sections as $section => $entries) {
                // Detach referenced section slots before adding message-local services.
                $definitions[$section] = $entries;
            }
            $this->assertRuntimeServicesUnbound($definitions);
            $services = $definitions[ConfigKey::SERVICES] ?? [];
            if (!is_array($services)) {
                throw new InvalidArgumentException('Message dependency services must be a map.');
            }
            $definitions[ConfigKey::SERVICES] = array_replace($services, [
                Message::class => $message,
                ProcessingContext::class => $context,
                MessageCleanupInterface::class => new CleanupRegistration($cleanup),
            ]);
            $scope = (new ContainerFactory())->create($this->config, new DependencyDefinitions($definitions));
            $scope->service($handlerId, MessageHandlerInterface::class)->handle($message, $context);
        } catch (Throwable $failure) {
            $handlerFailure = $failure;
        }

        $cleanupFailures = $cleanup->close();
        if ($cleanupFailures !== []) {
            throw new ScopeCleanupException($handlerFailure, $cleanupFailures);
        }
        if ($handlerFailure !== null) {
            throw $handlerFailure;
        }
    }

    /** @param array<string,mixed> $definitions */
    private function assertRuntimeServicesUnbound(array $definitions): void
    {
        foreach ([ConfigKey::SERVICES, ConfigKey::FACTORIES, ConfigKey::ALIASES, ConfigKey::INVOKABLES, ConfigKey::DELEGATORS] as $section) {
            $entries = $definitions[$section] ?? [];
            if (!is_array($entries)) {
                throw new InvalidArgumentException('Message dependency sections must be maps or lists.');
            }
            foreach ($entries as $id => $definition) {
                $target = $definition instanceof InvokableDefinition ? $definition->value : $definition;
                if (self::runtimeId($id)
                    || (($section === ConfigKey::ALIASES || $section === ConfigKey::INVOKABLES) && self::runtimeId($target))) {
                    throw new InvalidArgumentException('Message, ProcessingContext and MessageCleanupInterface cannot be rebound, aliased or decorated.');
                }
            }
        }
    }

    private static function runtimeId(mixed $id): bool
    {
        if (!is_string($id)) {
            return false;
        }
        // Inspect already declared PHP aliases without causing application autoloading.
        if (class_exists($id, false) || interface_exists($id, false)) {
            $id = (new ReflectionClass($id))->getName();
        }
        $id = strtolower(ltrim($id, '\\'));
        return $id === strtolower(Message::class) || $id === strtolower(ProcessingContext::class) || $id === strtolower(MessageCleanupInterface::class);
    }
}

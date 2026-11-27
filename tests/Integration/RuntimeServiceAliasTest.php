<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Tests\Integration;

use Componenta\Config\Config;
use Componenta\Config\ConfigKey;
use Componenta\Config\ContainerValue;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\HandlerMap;
use Componenta\Queue\App\MessageCleanupInterface;
use Componenta\Queue\App\ScopedMessageHandler;
use Componenta\Queue\CountAccuracy;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\Handler\CallbackHandler;
use Componenta\Queue\Message;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingContext;

final class AliasGuardBorrowedService
{
}

function aliasGuardContext(): ProcessingContext
{
    return new ProcessingContext(new DeliveryMetadata('jobs', 0, 1, CountAccuracy::Exact, new \DateTimeImmutable('2026-11-27T00:00:00Z')), null);
}

function aliasGuardHandler(DependencyDefinitions $definitions): ScopedMessageHandler
{
    return new ScopedMessageHandler(
        new HandlerMap([new HandlerBinding('alias.work', 1, 'alias.handler')]),
        new Config([], new Environment([])),
        $definitions,
    );
}

it('rejects a declared PHP alias of a fixed runtime service before constructing a handler', function (string $type, string $alias): void {
    class_alias($type, $alias);
    $constructed = false;
    $borrowed = match ($type) {
        Message::class => new Message('forged', new MessageType('alias.work', 1), ''),
        ProcessingContext::class => aliasGuardContext(),
        MessageCleanupInterface::class => new class () implements MessageCleanupInterface {
            public function defer(\Closure $cleanup): void
            {
            }
        },
    };
    $handler = aliasGuardHandler(new DependencyDefinitions([
        ConfigKey::SERVICES => [$alias => $borrowed],
        ConfigKey::FACTORIES => [
            'alias.handler' => static function (ContainerValue $container) use ($alias, &$constructed): MessageHandlerInterface {
                $container->get($alias);
                $constructed = true;
                return new CallbackHandler(static function (): void {
                });
            },
        ],
    ]));

    expect(fn () => $handler->handle(new Message('actual', new MessageType('alias.work', 1), ''), aliasGuardContext()))
        ->toThrow(\InvalidArgumentException::class)
        ->and($constructed)->toBeFalse();
})->with([
    'message' => [Message::class, __NAMESPACE__ . '\\DeclaredMessageAlias'],
    'processing context' => [ProcessingContext::class, __NAMESPACE__ . '\\DeclaredContextAlias'],
    'cleanup interface' => [MessageCleanupInterface::class, __NAMESPACE__ . '\\DeclaredCleanupAlias'],
]);

it('allows an ordinary user service alias without autoloading unresolved service IDs during the guard', function (): void {
    $alias = __NAMESPACE__ . '\\DeclaredUserServiceAlias';
    class_alias(AliasGuardBorrowedService::class, $alias);
    $unloadedId = __NAMESPACE__ . '\\UnloadedServiceId';
    $borrowed = new AliasGuardBorrowedService();
    $autoloaded = [];
    $observed = [];
    $loader = static function (string $class) use ($unloadedId, &$autoloaded): void {
        if ($class === $unloadedId) {
            $autoloaded[] = $class;
        }
    };
    $handler = aliasGuardHandler(new DependencyDefinitions([
        ConfigKey::SERVICES => [$alias => $borrowed, $unloadedId => $borrowed],
        ConfigKey::FACTORIES => [
            'alias.handler' => static function (ContainerValue $container) use ($alias, $unloadedId, &$observed): MessageHandlerInterface {
                $observed = [$container->get($alias), $container->get($unloadedId), $container->get(Message::class, Message::class)];
                return new CallbackHandler(static function (): void {
                });
            },
        ],
    ]));
    $message = new Message('actual', new MessageType('alias.work', 1), '');
    spl_autoload_register($loader);
    try {
        $handler->handle($message, aliasGuardContext());
    } finally {
        spl_autoload_unregister($loader);
    }

    expect($observed)->toBe([$borrowed, $borrowed, $message])
        ->and($autoloaded)->toBe([]);
});

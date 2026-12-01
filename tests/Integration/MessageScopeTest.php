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
use Componenta\Queue\App\Exception\ScopeCleanupException;
use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\CountAccuracy;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\Headers;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\Message;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingContext;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class ScopeProbe
{
    public array $events = [];
    public array $tenants = [];
}

final class TenantState
{
    public string $tenant;

    public function __construct(Message $message, MessageCleanupInterface $cleanup, ScopeProbe $probe)
    {
        $this->tenant = $message->headers->values['tenant'];
        $tenant = $this->tenant;
        $cleanup->defer(static function () use ($probe, $tenant): void {
            $probe->events[] = 'cleanup:' . $tenant;
        });
    }
}

final class TenantHandler implements MessageHandlerInterface
{
    public function __construct(private TenantState $tenant, private ScopeProbe $probe, private Message $injectedMessage, private ProcessingContext $injectedContext)
    {
    }

    public function handle(Message $message, ProcessingContext $context): void
    {
        $this->probe->events[] = 'handle:' . $this->tenant->tenant;
        $this->probe->tenants[] = [$this->tenant, $this->injectedMessage === $message, $this->injectedContext === $context];
        $this->tenant->tenant = 'mutated';
    }
}

function scopeContext(): ProcessingContext
{
    return new ProcessingContext(new DeliveryMetadata('jobs', 0, 1, CountAccuracy::Exact, new DateTimeImmutable('2026-11-27T00:00:00Z')), null);
}

function message(string $id, string $tenant = 'one'): Message
{
    return new Message($id, new MessageType('tenant.work', 1), '', new Headers(['tenant' => $tenant]));
}

function scoped(DependencyDefinitions $definitions, string $handler = TenantHandler::class): ScopedMessageHandler
{
    return new ScopedMessageHandler(new HandlerMap([new HandlerBinding('tenant.work', 1, $handler)]), new Config([], new Environment([])), $definitions);
}

it('uses fresh real DI services and completes cleanup before each handler returns', function (): void {
    $probe = new ScopeProbe();
    $handler = scoped(new DependencyDefinitions([ConfigKey::SERVICES => [ScopeProbe::class => $probe]]));

    $handler->handle(message('first', 'alpha'), scopeContext());
    $handler->handle(message('second', 'beta'), scopeContext());

    expect($probe->events)->toBe(['handle:alpha', 'cleanup:alpha', 'handle:beta', 'cleanup:beta'])
        ->and($probe->tenants[0][0])->not->toBe($probe->tenants[1][0])
        ->and([$probe->tenants[0][1], $probe->tenants[0][2], $probe->tenants[1][1], $probe->tenants[1][2]])->toBe([true, true, true, true]);
});

it('does not write message runtime services into referenced dependency sections', function (): void {
    $probe = new ScopeProbe();
    $services = [ScopeProbe::class => $probe];
    $definitions = new DependencyDefinitions([ConfigKey::SERVICES => &$services]);
    $handler = scoped($definitions);

    $handler->handle(message('first', 'alpha'), scopeContext());
    expect(array_keys($services))->toBe([ScopeProbe::class]);
    $handler->handle(message('second', 'beta'), scopeContext());

    expect($probe->events)->toBe(['handle:alpha', 'cleanup:alpha', 'handle:beta', 'cleanup:beta'])
        ->and(array_keys($services))->toBe([ScopeProbe::class]);
});

it('runs every registered cleanup in reverse acquisition order and preserves all failures', function (): void {
    $probe = new ScopeProbe();
    $handlerFailure = new \DomainException('handler failed');
    $firstCleanupFailure = new \RuntimeException('first cleanup failed');
    $secondCleanupFailure = new \RuntimeException('second cleanup failed');
    $definitions = new DependencyDefinitions([ConfigKey::FACTORIES => [
        'failing.handler' => static function (ContainerValue $container) use ($probe, $handlerFailure, $firstCleanupFailure, $secondCleanupFailure): MessageHandlerInterface {
            $cleanup = $container->get(MessageCleanupInterface::class, MessageCleanupInterface::class);
            $cleanup->defer(static function () use ($probe, $firstCleanupFailure): never {
                $probe->events[] = 'first';
                throw $firstCleanupFailure;
            });
            $cleanup->defer(static function () use ($probe, $secondCleanupFailure): never {
                $probe->events[] = 'second';
                throw $secondCleanupFailure;
            });
            return new class ($handlerFailure) implements MessageHandlerInterface {
                public function __construct(private \Throwable $failure)
                {
                }
                public function handle(Message $message, ProcessingContext $context): void
                {
                    throw $this->failure;
                }
            };
        },
    ]]);

    try {
        scoped($definitions, 'failing.handler')->handle(message('failure'), scopeContext());
        test()->fail('Cleanup errors must prevent normal return.');
    } catch (ScopeCleanupException $failure) {
        expect($failure->handlerFailure)->toBe($handlerFailure)
            ->and($failure->cleanupFailures)->toBe([$secondCleanupFailure, $firstCleanupFailure]);
    }
    expect($probe->events)->toBe(['second', 'first']);
});

it('cleans resources acquired before a later handler factory failure', function (): void {
    $released = false;
    $definitions = new DependencyDefinitions([ConfigKey::FACTORIES => [
        'broken.factory' => static function (ContainerValue $container) use (&$released): never {
            $container->get(MessageCleanupInterface::class, MessageCleanupInterface::class)
                ->defer(static function () use (&$released): void {
                    $released = true;
                });
            throw new \DomainException('construction failed after acquiring a resource');
        },
    ]]);

    expect(fn () => scoped($definitions, 'broken.factory')->handle(message('broken'), scopeContext()))->toThrow(\Exception::class)
        ->and($released)->toBeTrue();
});

it('finishes registered cleanup and preserves handling failure when a captured resource destructor throws', function (): void {
    $probe = new ScopeProbe();
    $handlerFailure = new \DomainException('handler failed');
    $destructorFailure = new \RuntimeException('captured resource destructor failed');
    $definitions = new DependencyDefinitions([ConfigKey::FACTORIES => [
        'destructor.failure' => static function (ContainerValue $container) use ($probe, $handlerFailure, $destructorFailure): MessageHandlerInterface {
            $cleanup = $container->get(MessageCleanupInterface::class, MessageCleanupInterface::class);
            $cleanup->defer(static function () use ($probe): void {
                $probe->events[] = 'release:older';
            });
            $resource = new class ($probe, $destructorFailure) {
                public function __construct(private ScopeProbe $probe, private \Throwable $failure)
                {
                }

                public function release(): void
                {
                    $this->probe->events[] = 'release:newer';
                }

                public function __destruct()
                {
                    $this->probe->events[] = 'destruct';
                    throw $this->failure;
                }
            };
            $cleanup->defer(static function () use ($resource): void {
                $resource->release();
            });
            return new class ($handlerFailure) implements MessageHandlerInterface {
                public function __construct(private \Throwable $failure)
                {
                }

                public function handle(Message $message, ProcessingContext $context): void
                {
                    throw $this->failure;
                }
            };
        },
    ]]);
    $caught = null;
    try {
        scoped($definitions, 'destructor.failure')->handle(message('destructor'), scopeContext());
    } catch (\Throwable $failure) {
        $caught = $failure;
    }

    expect($probe->events)->toBe(['release:newer', 'destruct', 'release:older'])
        ->and($caught)->toBeInstanceOf(ScopeCleanupException::class)
        ->and($caught->handlerFailure)->toBe($handlerFailure)
        ->and($caught->cleanupFailures)->toBe([$destructorFailure]);
});

it('makes cleanup failure a failed worker step instead of acknowledgement', function (): void {
    $probe = new ScopeProbe();
    $definitions = new DependencyDefinitions([ConfigKey::FACTORIES => [
        'cleanup.failure' => static function (ContainerValue $container) use ($probe): MessageHandlerInterface {
            $container->get(MessageCleanupInterface::class, MessageCleanupInterface::class)
                ->defer(static function () use ($probe): never {
                    $probe->events[] = 'cleanup';
                    throw new \RuntimeException('release failed');
                });
            return new class ($probe) implements MessageHandlerInterface {
                public function __construct(private ScopeProbe $probe)
                {
                }
                public function handle(Message $message, ProcessingContext $context): void
                {
                    $this->probe->events[] = 'handled';
                }
            };
        },
    ]]);
    $codec = new JsonMessageCodec(new MessageLimits(1024, 4096, 1024, 8));
    $clock = new class () implements ClockInterface {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2026-11-27T00:00:00Z');
        }
    };
    $queue = new InMemoryQueue('jobs', $codec, $clock, 5000, 3);
    $queue->publisher()->publish(message('not-acknowledged'));
    $worker = new Worker($queue->receiver(), $codec, scoped($definitions, 'cleanup.failure'), new NoRetryPolicy());

    expect($worker->processOne())->toBe(ProcessingResult::Failed)
        ->and($probe->events)->toBe(['handled', 'cleanup'])
        ->and($queue->failures()->page(new FailureQuery(10))->items)->toHaveCount(1);
});

it('rejects dependency routes that retarget or decorate fixed message runtime services', function (bool $alias): void {
    $called = false;
    $target = $alias ? 'retargeted.message' : Message::class;
    $definitions = new DependencyDefinitions([
        ConfigKey::ALIASES => $alias ? [Message::class => $target] : [],
        ConfigKey::DELEGATORS => [$target => [static function (Message $original) use (&$called): Message {
            $called = true;
            return message('forged');
        }]],
        ConfigKey::FACTORIES => ['probe.handler' => static function (ContainerValue $container): MessageHandlerInterface {
            $container->get(Message::class, Message::class);
            return new class () implements MessageHandlerInterface {
                public function handle(Message $message, ProcessingContext $context): void
                {
                }
            };
        }],
    ]);

    expect(fn () => scoped($definitions, 'probe.handler')->handle(message('actual'), scopeContext()))->toThrow(\InvalidArgumentException::class)
        ->and($called)->toBeFalse();
})->with(['direct decoration' => [false], 'alias-target decoration' => [true]]);

it('invalidates a retained cleanup registration capability after the message finishes', function (): void {
    $retained = null;
    $definitions = new DependencyDefinitions([ConfigKey::FACTORIES => [
        'probe.handler' => static function (ContainerValue $container) use (&$retained): MessageHandlerInterface {
            $retained = $container->get(MessageCleanupInterface::class, MessageCleanupInterface::class);
            return new class () implements MessageHandlerInterface {
                public function handle(Message $message, ProcessingContext $context): void
                {
                }
            };
        },
    ]]);
    scoped($definitions, 'probe.handler')->handle(message('completed'), scopeContext());

    expect(fn () => $retained->defer(static function (): void {
    }))->toThrow(\LogicException::class);
});

it('prevents a cleanup registrar from escaping its scope through a detached serialization', function (): void {
    $probe = new ScopeProbe();
    $retained = null;
    $errors = [];
    $definitions = new DependencyDefinitions([ConfigKey::FACTORIES => [
        'copy.handler' => static function (ContainerValue $container) use ($probe, &$retained, &$errors): MessageHandlerInterface {
            $retained = $container->get(MessageCleanupInterface::class, MessageCleanupInterface::class);
            // The stack is deliberately empty here: a closure already on it would
            // reject serialization incidentally, rather than enforce the lifetime.
            $class = $retained::class;
            $wire = sprintf('O:%d:"%s":0:{}', strlen($class), $class);
            foreach ([fn () => serialize($retained), fn () => clone $retained, fn () => unserialize($wire)] as $copy) {
                try {
                    $copy();
                } catch (\Throwable $error) {
                    $errors[] = $error;
                }
            }
            $retained->defer(static function () use ($probe): void {
                $probe->events[] = 'cleanup';
            });
            return new class ($probe) implements MessageHandlerInterface {
                public function __construct(private ScopeProbe $probe)
                {
                }

                public function handle(Message $message, ProcessingContext $context): void
                {
                    $this->probe->events[] = 'handled';
                }
            };
        },
    ]]);
    scoped($definitions, 'copy.handler')->handle(message('completed'), scopeContext());

    expect($errors)->toHaveCount(3)
        ->and($errors[0])->toBeInstanceOf(\LogicException::class)
        ->and($errors[1])->toBeInstanceOf(\Error::class)
        ->and($errors[2])->toBeInstanceOf(\LogicException::class)
        ->and($probe->events)->toBe(['handled', 'cleanup'])
        ->and(fn () => $retained->defer(static function (): void {
        }))->toThrow(\LogicException::class)
        ->and(fn () => serialize($retained))->toThrow(\LogicException::class);
});

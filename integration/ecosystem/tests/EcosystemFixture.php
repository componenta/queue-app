<?php

declare(strict_types=1);

namespace Componenta\Queue\Ecosystem\Tests;

use Componenta\App\Build\ApplicationBuildRunner;
use Componenta\App\Config\ConfigDefinition;
use Componenta\App\Config\ConfigFactory;
use Componenta\App\ConfigProvider as AppProvider;
use Componenta\Config\ConfigKey as DependencyKey;
use Componenta\Config\ContainerValue;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\DI\ContainerFactory;
use Componenta\Queue\App\ConfigKey;
use Componenta\Queue\App\ConfigProvider as QueueProvider;
use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\MessageCleanupInterface;
use Componenta\Queue\Console\Command\WorkCommand;
use Componenta\Queue\Console\WorkerSession;
use Componenta\Queue\Cycle\PostgresQueue;
use Componenta\Queue\Cycle\QueueConfig;
use Componenta\Queue\Cycle\Schema;
use Componenta\Queue\Message;
use Componenta\Queue\MessageCodecInterface;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\MessageType;
use Componenta\Queue\PublisherInterface;
use Componenta\Queue\ReceiverInterface;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Stdlib\PathResolver;
use Cycle\Database\Config\Postgres\DsnConnectionConfig;
use Cycle\Database\Config\PostgresDriverConfig;
use Cycle\Database\Database;
use Cycle\Database\Driver\Postgres\PostgresDriver;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/** Owns one isolated database schema and one disposable real App composition. */
final class EcosystemFixture
{
    public readonly PostgresQueue $queue;
    public readonly CommandRegistry $commands;
    public readonly MessageCodecInterface $codec;
    public readonly MessageHandlerInterface $handler;
    public readonly string $schema;
    public readonly string $directory;
    public readonly ContainerValue $container;
    public ?ReceiverInterface $lastReceiver = null;
    public bool $failCleanup = false;
    public array $events = [];
    public array $operations = [];
    public array $resources = [];
    public array $cleanupStates = [];
    public int $openedSessions = 0;
    private readonly PostgresDriver $admin;
    private readonly PostgresDriver $driver;

    public function __construct(bool $prepared = false)
    {
        $dsn = getenv('QUEUE_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            throw new \RuntimeException('Set QUEUE_TEST_DSN to an isolated PostgreSQL database.');
        }
        $suffix = bin2hex(random_bytes(10));
        $this->schema = 'queue_ecosystem_' . $suffix;
        $this->directory = sys_get_temp_dir() . '/queue-ecosystem-' . $suffix;
        if (!mkdir($this->directory, 0700)) {
            throw new \RuntimeException('Could not create an isolated App directory.');
        }
        $connection = new DsnConnectionConfig(
            dsn: $dsn,
            user: (string) (getenv('QUEUE_TEST_USER') ?: 'queue_test'),
            password: getenv('QUEUE_TEST_PASSWORD') === false ? null : (string) getenv('QUEUE_TEST_PASSWORD'),
        );
        $this->admin = PostgresDriver::create(new PostgresDriverConfig(connection: $connection, schema: 'public', reconnect: false));
        $this->admin->execute('CREATE SCHEMA "' . $this->schema . '"');
        $this->driver = PostgresDriver::create(new PostgresDriverConfig(connection: $connection, schema: $this->schema, reconnect: false));
        $database = new Database('queue-ecosystem', '', $this->driver);
        Schema::install($database);

        $this->commands = new CommandRegistry([new CommandRegistration(
            BusinessCommand::class,
            new MessageType('business.execute', 1),
            'business',
            new CallbackCommandCodec(
                static fn (BusinessCommand $command): string => $command->value,
                static fn (string $body): BusinessCommand => new BusinessCommand($body),
            ),
            new ContextHeaders(['tenant' => 'tenant']),
        )]);
        $messageDefinitions = new DependencyDefinitions([DependencyKey::FACTORIES => [
            'queue.business.handler' => function (ContainerValue $scope): MessageHandlerInterface {
                $message = $scope->get(Message::class, Message::class);
                $tenant = $message->headers->values['cqrs-context-tenant'];
                $resource = new \stdClass();
                $resource->tenant = $tenant;
                $resource->closed = false;
                $this->resources[] = $resource;
                $this->events[] = 'open:' . $tenant;
                $scope->get(MessageCleanupInterface::class, MessageCleanupInterface::class)->defer(function () use ($resource, $message, $tenant): void {
                    $this->cleanupStates[] = $this->ledger($message->id)['state'];
                    $resource->closed = true;
                    $this->events[] = 'cleanup:' . $tenant;
                    if ($this->failCleanup) {
                        throw new \RuntimeException('Owned message resource could not be released.');
                    }
                });
                $terminal = new class ($this, $resource) implements OperationHandlerInterface {
                    public function __construct(private EcosystemFixture $fixture, private object $resource)
                    {
                    }
                    public function handle(OperationInterface $operation): OperationInterface
                    {
                        $this->fixture->operations[] = $operation;
                        $this->fixture->events[] = 'handle:' . $this->resource->tenant;
                        return $operation->withResult(new OperationResult('executed'));
                    }
                };
                $bus = new CommandBus($terminal, [new EnqueueMiddleware($this->commands, ['business' => $this->queue->publisher()])]);
                return new QueueCommandHandler($bus, $this->commands, 'business');
            },
        ]]);
        $settings = [
            ConfigKey::HANDLERS => [new HandlerBinding('business.execute', 1, 'queue.business.handler')],
            ConfigKey::MESSAGE_DEPENDENCIES => $messageDefinitions,
            ConfigKey::MESSAGE_LIMITS => ['maxBodyBytes' => 4096, 'maxWireBytes' => 16384, 'maxHeaderBytes' => 4096, 'maxJsonDepth' => 8],
        ];
        $definition = new ConfigDefinition([new AppProvider(), new QueueProvider(), static fn (): array => $settings]);
        $paths = new PathResolver($this->directory);
        $environment = new Environment(['APP_BUILD_ID' => 'queue-ecosystem-reviewed']);
        if ($prepared) {
            ApplicationBuildRunner::build($paths, $definition, $environment);
        }
        $composition = ConfigFactory::create($paths, $definition, $environment);
        $this->container = (new ContainerFactory())->create($composition->composition->config, $composition->composition->dependencies);
        $this->codec = $this->container->get(MessageCodecInterface::class, MessageCodecInterface::class);
        $this->handler = $this->container->get(MessageHandlerInterface::class, MessageHandlerInterface::class);
        $this->queue = new PostgresQueue($database, new QueueConfig('business', 10000, 5, 60000, 60000, 2000, 10, 10), $this->codec);
    }

    public function producer(?PublisherInterface $publisher = null): CommandBus
    {
        $terminal = new class () implements OperationHandlerInterface {
            public function handle(OperationInterface $operation): OperationInterface
            {
                throw new \LogicException('Registered asynchronous work must not execute in the producer.');
            }
        };
        return new CommandBus($terminal, [new EnqueueMiddleware($this->commands, ['business' => $publisher ?? $this->queue->publisher()])]);
    }

    public function work(int $maximum): array
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand(new WorkCommand(function (string $queue): WorkerSession {
            if ($queue !== 'business') {
                throw new \InvalidArgumentException('Unknown configured destination.');
            }
            ++$this->openedSessions;
            $this->lastReceiver = $this->queue->receiver();
            return new WorkerSession($this->lastReceiver, $this->codec, $this->handler, new NoRetryPolicy());
        }));
        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => 'queue:work', 'queue' => 'business', '--max-messages' => (string) $maximum, '--max-runtime-ms' => '2000', '--idle-wait-ms' => '5']);
        return ['status' => $status, 'report' => json_decode(trim($tester->getDisplay()), true, 32, JSON_THROW_ON_ERROR)];
    }

    public function ledger(string $messageId): array
    {
        $statement = $this->driver->query('SELECT state, logical_id, generation, retry_count, delivery_count FROM "' . $this->schema . '".queue_messages WHERE logical_id = :id', ['id' => $messageId]);
        try {
            return $statement->fetch() ?: throw new \RuntimeException('The durable publication is absent.');
        } finally {
            $statement->close();
        }
    }

    public function countMessages(): int
    {
        $statement = $this->driver->query('SELECT count(*) AS total FROM "' . $this->schema . '".queue_messages');
        try {
            return (int) $statement->fetch()['total'];
        } finally {
            $statement->close();
        }
    }

    public function close(): void
    {
        $this->lastReceiver?->close();
        $this->driver->disconnect();
        try {
            $this->admin->execute('DROP SCHEMA "' . $this->schema . '" CASCADE');
        } finally {
            $this->admin->disconnect();
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->directory);
        }
    }
}

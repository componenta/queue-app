<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Componenta\App\Config\ConfigDefinition;
use Componenta\App\Config\ConfigFactory;
use Componenta\Config\ConfigKey as DependencyKey;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Queue\App\ConfigKey;
use Componenta\Queue\App\ConfigProvider;
use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\MessageCleanupInterface;
use Componenta\Queue\Headers;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\Message;
use Componenta\Queue\MessageCodecInterface;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingContext;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;
use Componenta\Stdlib\PathResolver;
use Psr\Clock\ClockInterface;

final class ExampleTenant
{
    public function __construct(public Message $message, MessageCleanupInterface $cleanup)
    {
        $id = $message->id;
        $cleanup->defer(static function () use ($id): void {
            fwrite(STDOUT, 'released ' . $id . PHP_EOL);
        });
    }
}

final class ExampleHandler implements MessageHandlerInterface
{
    public function __construct(private ExampleTenant $tenant)
    {
    }
    public function handle(Message $message, ProcessingContext $context): void
    {
        fwrite(STDOUT, 'handled tenant ' . $this->tenant->message->headers->values['tenant'] . PHP_EOL);
    }
}

$definition = new ConfigDefinition([
    new \Componenta\App\ConfigProvider(),
    new ConfigProvider(),
    static fn (): array => [
        ConfigKey::HANDLERS => [new HandlerBinding('example.work', 1, ExampleHandler::class)],
        ConfigKey::MESSAGE_DEPENDENCIES => new DependencyDefinitions([DependencyKey::FACTORIES => []]),
        ConfigKey::MESSAGE_LIMITS => ['maxBodyBytes' => 1024, 'maxWireBytes' => 4096, 'maxHeaderBytes' => 1024, 'maxJsonDepth' => 8],
    ],
]);
$composed = ConfigFactory::create(new PathResolver(dirname(__DIR__)), $definition, new Environment([]), source: true);
$container = (new ContainerFactory())->create($composed->config, $composed->dependencies);
$codec = $container->get(MessageCodecInterface::class, MessageCodecInterface::class);
$clock = new class () implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable();
    }
};
$queue = new InMemoryQueue('examples', $codec, $clock, 5000, 3);
$receiver = $queue->receiver();
$worker = new Worker($receiver, $codec, $container->get(MessageHandlerInterface::class, MessageHandlerInterface::class), new NoRetryPolicy());
try {
    foreach (['alpha', 'beta'] as $tenant) {
        $queue->publisher()->publish(new Message('example-' . $tenant, new MessageType('example.work', 1), '', new Headers(['tenant' => $tenant])));
        fwrite(STDOUT, $worker->processOne()->name . PHP_EOL);
    }
} finally {
    $receiver->close();
}

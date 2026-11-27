<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Benchmarks;

use Componenta\Config\Config;
use Componenta\Config\ConfigKey;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\Queue\App\Benchmarks\Support\AuditScopeHandler;
use Componenta\Queue\App\Benchmarks\Support\ScopeStats;
use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\HandlerMap;
use Componenta\Queue\App\ScopedMessageHandler;
use Componenta\Queue\CountAccuracy;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\Message;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingContext;
use PhpBench\Attributes as Bench;

#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
#[Bench\Revs(200)]
#[Bench\Iterations(5)]
#[Bench\ParamProviders('provideSizes')]
final class MessageScopeBench
{
    private ScopedMessageHandler $handler;
    private ScopeStats $stats;
    /** @var list<Message> */
    private array $messages;
    /** @var list<ProcessingContext> */
    private array $contexts;
    private int $calls = 0;

    /** @return iterable<string,array{services:int}> */
    public function provideSizes(): iterable
    {
        yield 'no extra services' => ['services' => 0];
        yield '100 extra services' => ['services' => 100];
        yield '1000 extra services' => ['services' => 1000];
    }

    /** @param array{services:int} $params */
    public function setUp(array $params): void
    {
        $this->stats = new ScopeStats();
        $services = [ScopeStats::class => $this->stats];
        $shared = new \stdClass();
        for ($index = 0; $index < $params['services']; ++$index) {
            $services['borrowed.' . $index] = $shared;
        }
        $this->handler = new ScopedMessageHandler(
            new HandlerMap([new HandlerBinding('audit.scope', 1, AuditScopeHandler::class)]),
            new Config([], new Environment([])),
            new DependencyDefinitions([ConfigKey::SERVICES => $services]),
        );
        $this->messages = [
            new Message('audit-scope-alpha', new MessageType('audit.scope', 1), 'alpha'),
            new Message('audit-scope-beta', new MessageType('audit.scope', 1), 'beta'),
        ];
        $this->contexts = [
            new ProcessingContext(new DeliveryMetadata('alpha', 0, 1, CountAccuracy::Exact, new \DateTimeImmutable('2026-11-27T00:00:00Z')), null),
            new ProcessingContext(new DeliveryMetadata('beta', 1, 2, CountAccuracy::Exact, new \DateTimeImmutable('2026-11-27T00:00:01Z')), null),
        ];
        $this->calls = 0;
    }

    /** @param array{services:int} $params */
    public function benchHandleAndClean(array $params): void
    {
        $slot = $this->calls % 2;
        $this->handler->handle($this->messages[$slot], $this->contexts[$slot]);
        ++$this->calls;
        if ($this->stats->handled !== $this->calls || $this->stats->cleaned !== $this->calls || $this->stats->constructed !== $this->calls) {
            throw new \RuntimeException('Every call must execute and finish its owned cleanup.');
        }
    }

    public function tearDown(): void
    {
        if ($this->calls === 0 || $this->stats->handled !== $this->calls || $this->stats->cleaned !== $this->calls) {
            throw new \RuntimeException('The workload did not complete.');
        }
    }
}

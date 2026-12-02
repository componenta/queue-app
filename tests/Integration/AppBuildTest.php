<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Tests\Integration;

use Componenta\App\Build\ApplicationBuildRunner;
use Componenta\App\Build\ApplicationBuilderInterface;
use Componenta\App\Build\BuildContext;
use Componenta\App\Build\BuildStore;
use Componenta\App\ConfigKey as AppKey;
use Componenta\ClassFinder\ClassIterator;
use Componenta\Config\ConfigKey as DependencyKey;
use Componenta\Config\Environment;
use Componenta\Queue\App\ConfigKey;
use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\HandlerMap;
use Componenta\Queue\App\HandlerMapFactory;
use Componenta\Queue\App\Tests\Fixtures\FirstDiscoveredHandler;
use Componenta\Queue\App\Tests\Fixtures\SecondDiscoveredHandler;
use Componenta\Queue\App\Tests\Support\AppFixture;
use Componenta\Queue\MessageCodecInterface;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\MessageType;

final class FailingQueueBuild implements ApplicationBuilderInterface
{
    public function build(BuildContext $build): void
    {
        throw new \DomainException('a later participant failed');
    }
}

it('keeps explicit source prepared and warm routes identical without runtime discovery or service construction', function (): void {
    $calls = 0;
    $fixture = new AppFixture([
        ConfigKey::HANDLERS => [new HandlerBinding('explicit.work', 1, 'unresolved.handler')],
        DependencyKey::DEPENDENCIES => [DependencyKey::FACTORIES => [
            'unresolved.handler' => static function () use (&$calls): never {
                ++$calls;
                throw new \LogicException('No handler may be constructed during registration.');
            },
            'queue.connection' => static function () use (&$calls): never {
                ++$calls;
                throw new \LogicException('No network during build.');
            },
        ]],
    ]);
    try {
        $source = $fixture->runtime()->get(HandlerMap::class, HandlerMap::class);
        $prepared = ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        $warm = $fixture->runtime();
        $warm->container->set(AppKey::DISCOVERY_SOURCE, new ClassIterator((static function (): \Generator {
            throw new \LogicException('Warm routes must not scan source.');
            yield;
        })()));
        $before = $fixture->files();

        expect($source->handlerFor(new MessageType('explicit.work', 1)))->toBe('unresolved.handler')
            ->and($warm->get(HandlerMap::class, HandlerMap::class)->handlerFor(new MessageType('explicit.work', 1)))->toBe('unresolved.handler')
            ->and($warm->get(MessageHandlerInterface::class))->toBeInstanceOf(MessageHandlerInterface::class)
            ->and($prepared->read(ConfigKey::HANDLERS_ARTIFACT))->not->toBeNull()
            ->and($calls)->toBe(0)
            ->and($fixture->files())->toBe($before);
    } finally {
        $fixture->close();
    }
});

it('builds newly discovered handlers from fresh DISCOVERY_SOURCE while warm registration retains its generation', function (): void {
    $fixture = new AppFixture(discovery: true);
    $fixture->discover('FirstDiscoveredHandler.php');
    try {
        $source = $fixture->runtime()->get(HandlerMap::class, HandlerMap::class);
        $first = ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        $warm = $fixture->runtime()->get(HandlerMap::class, HandlerMap::class);
        $fixture->discover('SecondDiscoveredHandler.php');
        $next = ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        $rebuilt = $fixture->runtime()->get(HandlerMap::class, HandlerMap::class);

        expect($source->bindings)->toEqual($warm->bindings)
            ->and($warm->bindings)->toHaveCount(1)
            ->and($rebuilt->handlerFor(new MessageType('discovered.second', 2)))->toBe(SecondDiscoveredHandler::class)
            ->and($next->generation)->not->toBe($first->generation)
            ->and($first->read(ConfigKey::HANDLERS_ARTIFACT))->not->toEqual($next->read(ConfigKey::HANDLERS_ARTIFACT));
    } finally {
        $fixture->close();
    }
});

it('invalidates prepared routes when explicit registration configuration changes', function (): void {
    $fixture = new AppFixture([ConfigKey::HANDLERS => [new HandlerBinding('work', 1, 'old.handler')]]);
    try {
        ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        $before = $fixture->files();
        $changed = $fixture->runtime([ConfigKey::HANDLERS => [new HandlerBinding('work', 1, 'new.handler')]]);

        expect($changed->get(HandlerMap::class, HandlerMap::class)->handlerFor(new MessageType('work', 1)))->toBe('new.handler')
            ->and($fixture->files())->toBe($before);
    } finally {
        $fixture->close();
    }
});

it('rejects a required prepared handler map after the configured routes change', function (): void {
    $fixture = new AppFixture([ConfigKey::HANDLERS => [new HandlerBinding('work', 1, 'old.handler')]]);
    try {
        ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        $store = new BuildStore(
            $fixture->directory . '/var/cache/build',
            'queue-test-release',
            requiredArtifacts: [ConfigKey::HANDLERS_ARTIFACT],
        );
        $prepared = $store->load();
        expect($prepared?->isRequired(ConfigKey::HANDLERS_ARTIFACT))->toBeTrue();

        $factory = new HandlerMapFactory();
        $unchanged = $fixture->runtime();
        $unchanged->container->set(AppKey::PREPARED_BUILD, $prepared);
        expect($factory($unchanged)->handlerFor(new MessageType('work', 1)))->toBe('old.handler');

        $before = $fixture->files();
        $changed = $fixture->runtime([ConfigKey::HANDLERS => [new HandlerBinding('work', 1, 'new.handler')]]);
        $changed->container->set(AppKey::PREPARED_BUILD, $prepared);
        expect(fn () => $factory($changed))
            ->toThrow(\RuntimeException::class, 'Required build artifact "queue.handlers" has an incompatible queue handler map.');
        expect($fixture->files())->toBe($before);
    } finally {
        $fixture->close();
    }
});

it('rejects a structurally valid artifact that drops or substitutes explicit bindings', function (bool $substitute): void {
    $fixture = new AppFixture([ConfigKey::HANDLERS => [new HandlerBinding('explicit.work', 1, 'trusted.handler')]]);
    try {
        $first = ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        $payload = $first->read(ConfigKey::HANDLERS_ARTIFACT);
        $payload['handlers'] = $substitute ? [['type' => 'explicit.work', 'schemaVersion' => 1, 'serviceId' => 'wrong.handler']] : [];
        $store = new BuildStore($fixture->directory . '/var/cache/build', 'queue-test-release');
        $broken = $store->begin();
        $broken->write(ConfigKey::HANDLERS_ARTIFACT, $payload);
        $store->publish($broken);
        $before = $fixture->files();

        expect($fixture->runtime()->get(HandlerMap::class, HandlerMap::class)->handlerFor(new MessageType('explicit.work', 1)))->toBe('trusted.handler')
            ->and($fixture->files())->toBe($before);
    } finally {
        $fixture->close();
    }
})->with(['dropped route' => [false], 'substituted route' => [true]]);

it('falls back to fresh source for malformed optional handler artifacts without writing a replacement', function (): void {
    $fixture = new AppFixture(discovery: true);
    $fixture->discover('FirstDiscoveredHandler.php');
    try {
        $first = ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        $store = new BuildStore($fixture->directory . '/var/cache/build', 'queue-test-release');
        $broken = $store->begin();
        $broken->write(AppKey::DISCOVERY_ARTIFACT, $first->read(AppKey::DISCOVERY_ARTIFACT));
        $broken->write(ConfigKey::HANDLERS_ARTIFACT, ['malformed' => true]);
        $store->publish($broken);
        $fixture->discover('SecondDiscoveredHandler.php');
        $before = $fixture->files();
        $map = $fixture->runtime()->get(HandlerMap::class, HandlerMap::class);

        expect($map->handlerFor(new MessageType('discovered.second', 2)))->toBe(SecondDiscoveredHandler::class)
            ->and($fixture->files())->toBe($before);
    } finally {
        $fixture->close();
    }
});

it('obeys source override and deployment identity without runtime cache writes', function (): void {
    $fixture = new AppFixture(discovery: true);
    $fixture->discover('FirstDiscoveredHandler.php');
    try {
        ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        $fixture->discover('SecondDiscoveredHandler.php');
        $before = $fixture->files();
        $sourceOverride = $fixture->runtime(environment: new Environment(['APP_BUILD_ID' => 'queue-test-release', 'APP_DISCOVERY_SOURCE' => '1']));
        $newDeployment = $fixture->runtime(environment: new Environment(['APP_BUILD_ID' => 'next-release']));

        expect($sourceOverride->get(HandlerMap::class, HandlerMap::class)->bindings)->toHaveCount(2)
            ->and($newDeployment->get(HandlerMap::class, HandlerMap::class)->bindings)->toHaveCount(2)
            ->and($fixture->files())->toBe($before);
    } finally {
        $fixture->close();
    }
});

it('does not publish a partial map when another builder fails and cleans only the App publication pointer', function (): void {
    $fixture = new AppFixture([ConfigKey::HANDLERS => [new HandlerBinding('work', 1, 'handler')]]);
    try {
        $first = ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        file_put_contents($fixture->directory . '/var/cache/foreign.txt', 'belongs to another component');
        $definition = $fixture->definition([AppKey::BUILDERS => [FailingQueueBuild::class]]);
        expect(fn () => ApplicationBuildRunner::build($fixture->paths, $definition, $fixture->environment))->toThrow(\DomainException::class);
        $store = new BuildStore($fixture->directory . '/var/cache/build', 'queue-test-release');
        expect($store->load()->generation)->toBe($first->generation);

        ApplicationBuildRunner::clean($fixture->paths);
        expect($store->load())->toBeNull()
            ->and(file_get_contents($fixture->directory . '/var/cache/foreign.txt'))->toBe('belongs to another component')
            ->and($first->read(ConfigKey::HANDLERS_ARTIFACT))->not->toBeNull();
    } finally {
        $fixture->close();
    }
});

it('detects conflicting discovered and explicit aliases before publishing a map', function (): void {
    $fixture = new AppFixture([ConfigKey::HANDLERS => [new HandlerBinding('discovered.first', 1, FirstDiscoveredHandler::class)]], discovery: true);
    $fixture->discover('FirstDiscoveredHandler.php');
    try {
        expect(fn () => $fixture->runtime()->get(HandlerMap::class))->toThrow(\Exception::class)
            ->and(fn () => ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment))->toThrow(\Exception::class)
            ->and(is_file($fixture->directory . '/var/cache/build/current.json'))->toBeFalse();
    } finally {
        $fixture->close();
    }
});

it('constructs the configured codec only on explicit runtime resolution', function (): void {
    $fixture = new AppFixture([ConfigKey::MESSAGE_LIMITS => [
        'maxBodyBytes' => 1024, 'maxWireBytes' => 4096, 'maxHeaderBytes' => 1024, 'maxJsonDepth' => 8,
    ]]);
    try {
        ApplicationBuildRunner::build($fixture->paths, $fixture->definition(), $fixture->environment);
        expect($fixture->runtime()->get(MessageCodecInterface::class))->toBeInstanceOf(MessageCodecInterface::class);
    } finally {
        $fixture->close();
    }
});

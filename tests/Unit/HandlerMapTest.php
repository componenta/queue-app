<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Tests\Unit;

use Componenta\Queue\App\HandlerBinding;
use Componenta\Queue\App\HandlerMap;
use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\MessageType;

it('routes exact alias and schema pairs without constructing services', function (): void {
    $first = new HandlerBinding('invoice.generate', 1, 'invoice.handler.v1');
    $second = new HandlerBinding('invoice.generate', 2, 'invoice.handler.v2');
    $map = new HandlerMap([$first, $second]);

    expect($map->handlerFor(new MessageType('invoice.generate', 1)))->toBe('invoice.handler.v1')
        ->and($map->handlerFor(new MessageType('invoice.generate', 2)))->toBe('invoice.handler.v2')
        ->and($map->bindings)->toBe([$first, $second]);
});

it('rejects ambiguous duplicate registrations even when they name the same service', function (): void {
    $binding = new HandlerBinding('invoice.generate', 1, 'invoice.handler');

    expect(fn () => new HandlerMap([$binding, $binding]))->toThrow(\InvalidArgumentException::class);
});

it('rejects unknown types without probing their names as classes', function (): void {
    $autoloaded = [];
    $loader = static function (string $class) use (&$autoloaded): void {
        $autoloaded[] = $class;
    };
    $map = new HandlerMap([new HandlerBinding('known.command', 1, 'trusted.handler')]);
    $unknown = new MessageType('not.registered', 1);
    class_exists(PermanentMessageException::class);
    spl_autoload_register($loader);
    try {
        expect(fn () => $map->handlerFor($unknown))->toThrow(PermanentMessageException::class);
    } finally {
        spl_autoload_unregister($loader);
    }
    expect($autoloaded)->toBe([]);
});

it('validates handler service identifiers before registration', function (string $service): void {
    expect(fn () => new HandlerBinding('invoice.generate', 1, $service))->toThrow(\InvalidArgumentException::class);
})->with(['empty' => [''], 'control' => ["handler\0service"], 'invalid UTF-8' => ["handler\xff"]]);

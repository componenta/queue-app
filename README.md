# Componenta Queue App

[Русская документация](README.ru.md)

App configuration, prepared handler registration, and one dependency lifetime per message for [Componenta Queue](https://github.com/componenta/queue).

The package supplies a `MessageHandlerInterface` implementation that selects a handler by an explicit message alias and schema version, creates its dependencies with Componenta DI, and completes all registered cleanup before returning to the worker. The queue worker retains responsibility for delivery settlement and retry decisions.

## Compatibility and development status

The production requirements target PHP 8.5.13+, Queue 1, **App 6's unified application build API**, DI 6, Config 4, and Class Finder 2.2. These are intended compatible version ranges. Some target Componenta versions are development branches, not published stable releases; App 5 does not provide the required build contract.

The checked development graph uses exact reviewed source commits and honest `*.x-dev` versions. It is isolated in `composer.dev.json`; the production manifest contains no path repositories, stability relaxation, or development branch masquerading as a stable release. See [the reproducible development setup](DEVELOPMENT.md).

## Register handlers explicitly

Add `Componenta\Queue\App\ConfigProvider` to an App `ConfigDefinition`, after App's provider. It is also advertised through Composer's `extra.componenta.config-providers` metadata for applications that explicitly enable package-provider composition.

```php
use Componenta\App\Config\ConfigDefinition;
use Componenta\Config\DependencyDefinitions;
use Componenta\Queue\App\ConfigKey;
use Componenta\Queue\App\ConfigProvider;
use Componenta\Queue\App\HandlerBinding;

$definition = new ConfigDefinition([
    new \Componenta\App\ConfigProvider(),
    new ConfigProvider(),
    static fn (): array => [
        ConfigKey::HANDLERS => [
            new HandlerBinding('invoice.send', 1, InvoiceHandler::class),
        ],
        ConfigKey::MESSAGE_DEPENDENCIES => new DependencyDefinitions([]),
        ConfigKey::MESSAGE_LIMITS => [
            'maxBodyBytes' => 65_536,
            'maxWireBytes' => 98_304,
            'maxHeaderBytes' => 4_096,
            'maxJsonDepth' => 16,
        ],
    ],
]);
```

`InvoiceHandler` is your application class implementing Queue's `MessageHandlerInterface`. An empty message dependency definition permits DI's normal autowiring; provide explicit factories, aliases, invokables, or borrowed services when needed. Configuration uses the actual DI 6 callback ABI: a factory may accept `ContainerValue` and the argument array, or a prefix of those parameters.

| Setting | Behavior |
| --- | --- |
| `ConfigKey::HANDLERS` | Ordered list of `HandlerBinding` values; default is empty. |
| `ConfigKey::DISCOVER_HANDLERS` | Boolean, default `false`; opts into attribute discovery. |
| `ConfigKey::MESSAGE_DEPENDENCIES` | `DependencyDefinitions` for the fresh message container; default is empty. |
| `ConfigKey::MESSAGE_LIMITS` | Exactly the four integer `MessageLimits` fields; required only when resolving the supplied JSON codec. |

The provider registers `HandlerMap`, `ScopedMessageHandler`, Queue's `MessageHandlerInterface` alias, and a lazy `MessageCodecInterface` factory. It registers the handler-map builder with App. Building registration never resolves message handlers or a queue connection. Codec limits are explicit application choices; the package does not invent payload budgets.

`HandlerMap` rejects duplicate alias/version pairs, including repeated identical registrations. Missing routes throw `PermanentMessageException` before a message container is created. A wire alias is never treated as a PHP class name or passed to autoloading. The service ID is trusted application configuration, resolved only after the alias and schema have been admitted.

## Message lifetime and resource ownership

`ScopedMessageHandler(HandlerMap, Config, DependencyDefinitions)` creates a fresh real DI container for every accepted message. Its fixed runtime services are the exact `Message`, `ProcessingContext`, and a restricted `MessageCleanupInterface` registration capability.

```php
use Componenta\Queue\App\MessageCleanupInterface;
use Componenta\Queue\Message;

final class TenantResource
{
    public function __construct(Message $message, MessageCleanupInterface $cleanup)
    {
        // Acquire the resource owned by this message here.
        $cleanup->defer(function (): void {
            // Release that resource here.
        });
    }
}
```

Register cleanup immediately after successful acquisition, before resolving subsequent dependencies. Cleanup callbacks run in reverse registration order. Every callback runs even when another cleanup callback, handler construction, or handling fails. Cleanup finishes before a successful handler return can reach the worker's acknowledgement path.

Each cleanup callback is released before the next callback runs. If releasing its captured objects invokes a destructor that throws, that error is collected alongside the other cleanup failures and does not skip the remaining callbacks.

A cleanup failure throws `ScopeCleanupException`. Its `handlerFailure` preserves the original handling or construction error, and `cleanupFailures` retains every cleanup error in execution order. A handler-only failure is rethrown unchanged. Cleanup failure therefore prevents acknowledgement; retry policy still determines the worker's failure transition.

Only resources whose cleanup is registered are released automatically. Objects explicitly supplied in the message definition's `SERVICES` are **borrowed** and may be shared intentionally; the package does not close or reset them. The application/root container is not copied into the message container. Use per-message factories for tenant or request state, and pass immutable or otherwise safely shared application services explicitly. A fresh container cannot undo external state changes made by application code.

Message definitions may not bind, alias, or decorate the three runtime IDs, including alias endpoints, alternate PHP class-name spelling, and PHP class/interface aliases already declared before handling. This validation does not invoke autoloading; ordinary user-service aliases remain supported. Retaining a cleanup registrar does not extend the lifetime: calling `defer()` after handling finishes throws `LogicException`. Live cleanup registrars cannot be cloned, serialized, or unserialized into a detached scope. Dependency factory callbacks remain trusted application code. The guard does not attempt to prevent a trusted factory or autoloader from declaring new aliases or changing services after validation.

The [runnable scoped worker example](examples/scoped-worker.php) handles two tenants, prints each release before `Acknowledged`, and always closes its receiver.

## Optional attribute discovery

Enable `DISCOVER_HANDLERS` and provide App's `DiscoveryDefinition` with the relevant source directories. Annotate concrete handlers:

```php
use Componenta\Queue\App\AsQueueHandler;
use Componenta\Queue\Message;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\ProcessingContext;

#[AsQueueHandler('invoice.send', 1)]
final class InvoiceHandler implements MessageHandlerInterface
{
    public function handle(Message $message, ProcessingContext $context): void
    {
        // Decode the admitted application's payload and perform its work.
    }
}
```

Attributes are repeatable for deliberately supported aliases or schema versions. A discovered annotated class must implement `MessageHandlerInterface`. Explicit and discovered mappings share the same duplicate checks. Discovery produces descriptions; it does not instantiate handlers.

## Source, prepared, and warm application builds

`Build\HandlersBuilder` implements App's actual `ApplicationBuilderInterface`. It writes the complete `queue.handlers` artifact into App's current `BuildContext`; App publishes one complete generation only after all builders succeed. There is no queue-specific cache directory or publication pointer.

```php
use Componenta\App\Build\ApplicationBuildRunner;

$prepared = ApplicationBuildRunner::build($paths, $definition, $environment);
// Normal ConfigFactory::create(...) then selects the published generation.
ApplicationBuildRunner::clean($paths);
```

The same App runner underlies application build/clean integration. Preparation uses fresh `App\ConfigKey::DISCOVERY_SOURCE`; it cannot accidentally rebuild an older runtime discovery snapshot. The artifact contains only alias, schema version, service ID, and a registration-configuration fingerprint. It contains no handler objects, closures, messages, or transport connections.

Warm registration validates the artifact and uses it without traversing source. Explicit registration changes invalidate the fingerprint. Missing or invalid optional artifacts fall back to fresh source without writing any runtime cache. `APP_DISCOVERY_SOURCE=1` selects source mode; `APP_BUILD_ID` must change for a new deployment whose discovered classes have changed. Existing warm containers retain their selected immutable map until application restart/rebootstrap.

App owns publication, atomicity, and cleaning. A failed later builder leaves the prior generation selected. `clean()` unpublishes App's current pointer; existing prepared readers retain their generation and unrelated files are untouched. Generation retention and offline removal remain App/deployment responsibilities.

**Required-artifact policy boundary:** App's `requiredArtifacts` checks still reject missing, unreadable, and schema-incompatible required files. The reviewed App API does not expose the requirement policy to module payload validators. Consequently, queue-specific payload or registration-fingerprint rejection currently uses source fallback even when App has accepted the file as required. Do not treat `requiredArtifacts: ['queue.handlers']` as a guarantee that semantic queue-map fallback is disabled.

## Compose other queue packages

Transport selection, receivers, retry policies, and worker supervision are ordinary Queue ports. This package has no dependency on Cycle, CQRS, or the queue Console package.

A `cqrs-queue` handler can be registered like any `MessageHandlerInterface`, with its explicit command registry and context allowlist. A `queue-console` command factory can resolve the configured scoped handler when it creates a `WorkerSession`. Keep receiver/transport creation inside that execution factory so command listing and help remain independent of queue I/O.

## Performance workloads

After the [development setup](DEVELOPMENT.md), run the standalone PHPBench
workloads and the bounded memory probe:

```sh
composer bench -- --dump-file=queue-app-bench.xml
composer bench:memory
```

`AppBootstrapBench` discovers 100 real handler classes and compares fresh source
and prepared container creation with lookup in an already resolved `HandlerMap`.
It uses five iterations of 50 bootstraps, or 10,000 map lookups. Classes are
loaded during setup outside the timed region; this measures fresh application
composition in a warm PHP process, not cold process startup.

`MessageScopeBench` performs real DI creation, handling and cleanup with 0, 100
and 1,000 additional borrowed service entries, using five iterations of 200
messages. Alternating messages and contexts verify exact runtime identity; every
call also checks a fresh resource and completed cleanup. Neither workload performs
queue transport I/O or business work. PHPBench disables CLI OPcache in its supplied
configuration, and timings depend on the machine and runtime configuration.

`MemoryWorkload.php` runs only when invoked directly from the CLI. After 200
warmup messages, it processes five blocks of 2,000 messages with 100 additional
service entries. It calls `gc_collect_cycles()` before the baseline and after each
block, and emits JSON with live, allocated and peak memory. Live-memory samples
include the small retained result array. The probe checks the same identity and
cleanup invariants; it sets no machine-dependent timing or memory thresholds.

## Verification

Public-behavior tests cover routing admission, real DI lifetime isolation, cleanup ordering and combined failures, the worker's failure transition on cleanup errors, and actual App source/build/prepared/warm behavior. The preparation tests also exercise fresh discovery, invalidation, malformed maps, incomplete builds, and owned cleaning. They use the reviewed upstream source, not substitute App or DI implementations.

Run the development setup and `composer check` as described in [DEVELOPMENT.md](DEVELOPMENT.md). The package is MIT licensed; see [LICENSE](LICENSE).

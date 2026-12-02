# Reproducible development verification

CI checks the lowest and latest stable dependencies accepted by the production manifest. The optional source fixture below selects reviewed revisions for testing before their releases. Upstream checkouts remain pinned to their original commits.

## Reviewed sources

The exact development references are recorded in [tests/dependency-refs.json](tests/dependency-refs.json).

| Package | Development version | Exact source |
| --- | --- | --- |
| `componenta/queue` | `1.0.x-dev` | [e940a3c68aa31b890263b238af8758c8be522526](https://github.com/componenta/queue/commit/e940a3c68aa31b890263b238af8758c8be522526) |
| `componenta/backoff` | `1.0.x-dev` | [45a4a9804fcc399e95cdacc97d1800214fb4a573](https://github.com/componenta/backoff/commit/45a4a9804fcc399e95cdacc97d1800214fb4a573) |
| `componenta/app` | `6.0.x-dev` | [0a77c0ce0e29d116ccb6a45033f95a2d1f496166](https://github.com/componenta/app/commit/0a77c0ce0e29d116ccb6a45033f95a2d1f496166) |
| `componenta/di` | `6.0.x-dev` | [e4f19ab9a9f6bd18da85fc52c8d478433a32baec](https://github.com/componenta/di/commit/e4f19ab9a9f6bd18da85fc52c8d478433a32baec) |
| `componenta/config` | `4.0.x-dev` | [4685e71d86500a7b51f4a773bb3022dd787fba7f](https://github.com/componenta/config/commit/4685e71d86500a7b51f4a773bb3022dd787fba7f) |
| `componenta/class-finder` | `2.2.x-dev` | [59cfaaa19b9c9c1abaf14464a007dbe9754162b4](https://github.com/componenta/class-finder/commit/59cfaaa19b9c9c1abaf14464a007dbe9754162b4) |
| `componenta/reflection` | `3.0.x-dev` | [f19a363e9e09a9d32f60c768f16e02fd8c93b631](https://github.com/componenta/reflection/commit/f19a363e9e09a9d32f60c768f16e02fd8c93b631) |
| `componenta/validation` | `3.2.x-dev` | [183f5481b8df327747fbab35e3088b5330aa3546](https://github.com/componenta/validation/commit/183f5481b8df327747fbab35e3088b5330aa3546) |

The App 6 revision includes `PreparedBuild::isRequired()`. The optional source setup also pins the [File Writer](https://github.com/componenta/file-writer/commit/958ba06fc88f83424a3ab5dab0c7f28387163255) and [Resource Stream Writer](https://github.com/componenta/resource-stream-writer/commit/1d80b96c2a4f5a1c26d3697252c97e6ff0a3e19e) revisions used by App to publish builds.

## Commands

Use PHP 8.5.13 or later in the supported PHP 8 range, Composer 2, and Git. Test dependencies require the usual PHPUnit XML/DOM/mbstring extensions. Run from this repository:

```sh
php tools/prepare-dev.php
composer validate --strict
COMPOSER=composer.dev.json composer update --no-interaction --prefer-dist
composer check
php examples/scoped-worker.php
```

`prepare-dev.php` checks out absent dependencies into the sibling directories specified in the fixture, validates their exact commits and self-declared development aliases, and generates `composer.dev.json` from the production manifest. An existing checkout at another commit or with tracked changes is rejected; the script never resets someone's work. Select the reviewed commit explicitly in a disposable checkout before rerunning.

Development path repositories affect this root fixture only. They preserve the upstream `*.x-dev` aliases. The fixture accepts development versions of the pinned packages and resolves other dependencies using stable releases. Lock files are local artifacts. The exact Componenta source references are versioned with the fixture.

`composer check` runs Pest, PHPStan at maximum level with no ignored errors or baseline, and the PSR-12 style check. `composer cs:fix` formats only this package's `src`, `tests`, `tools`, `examples`, and `benchmarks`. The independent `integration/ecosystem` fixture has its own dependency graph and verification; the package formatter does not descend into it or its vendor directory.

The example's output is:

```text
handled tenant alpha
released example-alpha
Acknowledged
handled tenant beta
released example-beta
Acknowledged
```

## Behavioral evidence

The implementation followed red/green development against public behavior. Focused initial runs failed because the requested routing, scope, and App integration classes were absent. Later regression tests first reproduced concrete defects: runtime service decoration through DI could replace the injected message, a structurally valid prepared map could drop or substitute an explicit route, and a referenced dependency section could receive message-local services and break the next message. The implementation now rejects those definitions, invalidates those payloads, and detaches definition section references before adding runtime services.

A later public DI probe showed that an already declared PHP class/interface alias could bypass the runtime-service guard. Three regression cases first failed for aliases of `Message`, `ProcessingContext` and `MessageCleanupInterface`. The guard now resolves already declared names without invoking autoloading. An ordinary application-service alias remains valid, and an unresolved service ID does not trigger autoload during validation. The full package suite passed **29 tests / 71 assertions**, maximum-level PHPStan and PSR-12 checks on the reviewed App source.

The package tests use actual App `ConfigFactory`, `ApplicationBuildRunner`, `BuildStore`, and actual DI `ContainerFactory`. They cover:

- Exact alias/schema admission and duplicate rejection before handler creation.
- Independent tenant state for consecutive messages, and fixed message/context injection.
- All registered cleanup running before successful return, including cleanup after a later dependency factory fails.
- Preservation of handler and cleanup errors, rejection of retained cleanup registration, and the real Queue worker's failure outcome instead of acknowledgement.
- Equivalent explicit and discovered registration across source, prepared, and warm modes.
- Fresh `DISCOVERY_SOURCE` on preparation and fallback, deployment/configuration invalidation, and no runtime cache writes.
- Malformed map fallback, complete-generation publication, failed later builders preserving the previous publication, and App-owned cleaning.
- Lazy codec construction with explicit application limits, without handler or transport creation during build.

Assertions about worker outcomes are performed outside handlers, so the worker cannot swallow assertion failures as ordinary business exceptions. Test doubles record effects or make unintended discovery/service creation fail; they do not replace the framework integration under test.

The prepared map is a trusted application build artifact subject to App's file validation. An optional map with incompatible contents or outdated handler registrations falls back to the current source configuration. An incompatible required map aborts startup and the deployment must be rebuilt before resuming prepared startup.

## Full review and benchmark validation

The [five-package review](https://github.com/componenta/queue/blob/e940a3c68aa31b890263b238af8758c8be522526/docs/full-review.md)
records the architecture, stability, security boundaries and measured performance.
The App suite was repeated with the exact dependencies above: **29 tests / 71
assertions**, maximum-level PHPStan and PSR-12 checks passed. The real scoped-worker
example handled and released both tenant resources before acknowledgment.

The portable benchmark toolkit was also checked after installing PHPBench 1.7.1:
configured discovery ran four subjects with six variants without errors or
warnings, and the standalone memory entry point emitted six valid samples through
10,200 completed scopes. Maximum-level analysis of `benchmarks` passed separately:

```sh
php vendor/bin/phpstan analyse --no-progress benchmarks
```

These short packaging checks are distinct from the original statistical workloads
in the review. The dependency audit reported no known advisories in the updated
development lock. Composer also reported abandoned `doctrine/annotations` 2.0.2,
required by PHPBench 1.7.1; both packages are development dependencies and do not
enter the ecosystem consumer's runtime graph through this package.

## Whole ecosystem check

The [separate ecosystem fixture](integration/ecosystem/README.md) installs all five
queue packages and runs the real PostgreSQL / Console / App / CQRS composition.
Its four scenarios and 68 assertions supplement the 29 package scenarios and 71
assertions. It includes source and prepared App startup, tenant isolation, cleanup
before acknowledgment, cleanup failure with console redrive, and exact publication
recovery. Its dependencies do not become queue-app runtime requirements.

# Queue ecosystem composition check

This is a separate development consumer, outside the queue-app runtime dependency
graph. It composes all five queue packages with actual App 6, DI 6, Config 4,
CQRS, Symfony Console and PostgreSQL. The CI fixture tests the current Queue App
checkout with the rest of the graph resolved from stable releases.

## Local working copies

For development with sibling repositories such as `queue-app`, `config` and
`queue-cycle`, run these commands from `integration/ecosystem` with the isolated
PostgreSQL settings shown below.

```sh
python3 prepare-dependencies.py --local
export COMPOSER=composer.local.json
composer update
composer validate --strict --check-lock
composer test
```

This mode uses the current files, including uncommitted changes. It checks the
package names and projected versions and leaves all Git checkouts untouched.
Preparation checks the transitive Componenta requirements of the sibling manifests. Composer checks the installed paths and projected versions after generating the autoloader and before testing. A release archive cannot satisfy a local source check.

Run `composer update` when switching between local, pinned and release graphs
because they share the same vendor directory.

## Released dependencies

Set up PostgreSQL and PHP with `pdo_pgsql` and `pcntl`. The release fixture uses
the Queue App checkout at the planned `1.1.1` version and installs published
dependencies through Composer.

```sh
cd integration/ecosystem
python3 prepare-dependencies.py --releases
export COMPOSER=composer.release.json
composer update
export QUEUE_TEST_DSN='pgsql:host=127.0.0.1;port=5432;dbname=queue_conformance;connect_timeout=5'
export QUEUE_TEST_USER=queue_test
export QUEUE_TEST_PASSWORD=queue_test
composer test
```

Use an isolated PostgreSQL 16+ database whose role may create and drop schemas.
The suite owns random schema and temporary App directory names and removes them
after each scenario. A missing DSN fails explicitly. Each CI run uploads the lock
for the graph it tested.

## Pinned sources

Use a fresh workspace with this repository
checked out as `componenta-queue-app`. Run `python3 prepare-dependencies.py` without
`--releases`. Run `composer update` and `composer test` with the default
`composer.json`. The preparation script creates sibling checkouts at the exact commits in
[the shared source list](../../tests/dependency-refs.json) and
[the ecosystem additions](dependencies.json). It refuses to modify existing dirty or
differently pinned checkouts.

## What it verifies

| Scenario | Observed boundary |
| --- | --- |
| Two commands, source App composition | Publication remains asynchronous; each delivery gets fresh services and context; cleanup sees the durable row still leased; acknowledgment follows |
| The same sequence after real App build | The prepared registration works through the real ConfigFactory and DI container without changing execution semantics |
| Cleanup failure and console redrive | A successful business handler followed by cleanup failure becomes a durable failed message; redrive preserves identity, resets counters and creates a new processing generation |
| Publication accepted but confirmation unavailable | The CQRS exception retains the exact Message, delay and destination; retrying that publication creates no additional PostgreSQL row and executes with original provenance |

The publication fault is a deterministic decorator that throws after a real
database publication. The adapter's own suite separately drops actual PostgreSQL
COMMIT protocol messages. This composition test does not relabel a decorator as
a network failure experiment.

The tests assert outside handlers and callbacks. They inspect actual ledger
state at cleanup and after the worker run, preserve distinct original/execution
operation IDs, verify trusted synchronous consumption without enqueue recursion,
and confirm that the Console-owned receiver closes after its message limit.
Failure listings are checked for accidental body disclosure.

Initial local execution: **4 tests, 68 assertions**, PHP 8.5.13, PostgreSQL 17.12,
Symfony Console 8.1.12. Business effects can execute again after failure or redrive.
Application handlers must account for repeated execution.

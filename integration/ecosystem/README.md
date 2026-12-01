# Queue ecosystem composition check

This is a separate development consumer, outside the queue-app runtime dependency
graph. It composes all five queue packages with actual App 6, DI 6, Config 4,
CQRS 5, Symfony Console and PostgreSQL. The production manifests retain their
intended release constraints. Only this explicit test root accepts development
lines. Reflection 3.0.0 and Validation 3.2.0 checkouts are the real published tags.

## Reproduce

Use a fresh workspace with this repository checked out as `componenta-queue-app`.
The preparation script creates sibling dependency checkouts at the exact commits
in [dependencies.json](dependencies.json). It refuses to modify an existing dirty
or differently pinned checkout.

```sh
cd componenta-queue-app/integration/ecosystem
python3 prepare-dependencies.py
composer update
export QUEUE_TEST_DSN='pgsql:host=127.0.0.1;port=5432;dbname=queue_conformance;connect_timeout=5'
export QUEUE_TEST_USER=queue_test
export QUEUE_TEST_PASSWORD=queue_test
composer test
```

Use an isolated PostgreSQL 16+ database whose role may create and drop schemas.
The suite owns random schema and temporary App directory names and removes them
after each scenario. A missing DSN fails explicitly. No SQLite or mocked database
is substituted. Composer's path-reference mode is `config`; source identity is
verified by the pinned checkout preparation. Each CI run resolves a fresh graph
and uploads its generated lockfile as a workflow artifact, so the exact external
dependency versions can be reproduced without committing a stale fixture lock.
The fixture explicitly selects audited Backoff and Clock development revisions
and the compatible Caster development revision. This uses Composer's documented
[path reference configuration](https://getcomposer.org/doc/05-repositories.md#path).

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
Symfony Console 8.1.12. The dedicated workflow repeats the pinned composition in
a fresh runner. Other Componenta packages remain on the previously verified
compatible dependency baseline until their new release lines can be resolved. Business effects can execute again after failure/redrive;
application idempotency remains required.

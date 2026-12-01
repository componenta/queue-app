<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Internal;

use Closure;
use Componenta\Queue\App\MessageCleanupInterface;

/** @internal A restricted registration capability injected into one message container. */
final readonly class CleanupRegistration implements MessageCleanupInterface
{
    public function __construct(private CleanupStack $stack)
    {
    }

    /** Registration authority belongs to a single live message scope. */
    private function __clone(): void
    {
    }

    /** @return array<array-key,mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('A message cleanup capability cannot be serialized.');
    }

    /** @param array<array-key,mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A message cleanup capability cannot be unserialized.');
    }

    #[\Override]
    public function defer(Closure $cleanup): void
    {
        $this->stack->register($cleanup);
    }
}

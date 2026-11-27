<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Internal;

use Closure;
use LogicException;
use Throwable;

/** @internal Only the scoped handler owns completion authority. */
final class CleanupStack
{
    /** @var list<Closure():void> */
    private array $callbacks = [];
    private bool $closed = false;

    /** @param Closure():void $callback */
    public function register(Closure $callback): void
    {
        if ($this->closed) {
            throw new LogicException('This message scope is already closing or closed.');
        }
        $this->callbacks[] = $callback;
    }

    /** @return list<Throwable> */
    public function close(): array
    {
        $this->closed = true;
        $failures = [];
        while ($this->callbacks !== []) {
            $callback = array_pop($this->callbacks);
            try {
                $callback();
            } catch (Throwable $failure) {
                $failures[] = $failure;
            }
            try {
                // Releasing closure captures can itself invoke a fallible destructor.
                /** @throws Throwable */
                unset($callback);
            } catch (Throwable $failure) {
                $failures[] = $failure;
            }
        }
        return $failures;
    }
}

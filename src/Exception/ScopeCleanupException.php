<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Exception;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class ScopeCleanupException extends RuntimeException
{
    /** @var non-empty-list<Throwable> */
    public readonly array $cleanupFailures;

    /** @param array<array-key,mixed> $cleanupFailures The constructor validates its public collection boundary. */
    public function __construct(public readonly ?Throwable $handlerFailure, array $cleanupFailures)
    {
        if ($cleanupFailures === [] || !array_is_list($cleanupFailures)) {
            throw new InvalidArgumentException('A scope cleanup failure requires a non-empty list of causes.');
        }
        $copy = [];
        foreach ($cleanupFailures as $failure) {
            if (!$failure instanceof Throwable) {
                throw new InvalidArgumentException('Each cleanup cause must be a Throwable.');
            }
            $copy[] = $failure;
        }
        $this->cleanupFailures = $copy;
        parent::__construct('Message scope cleanup failed.', previous: $handlerFailure ?? $copy[0]);
    }
}

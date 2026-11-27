<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Benchmarks\Support;

use Componenta\Queue\Message;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\ProcessingContext;

final class AuditScopeHandler implements MessageHandlerInterface
{
    public function __construct(private Message $message, private ProcessingContext $context, private ScopeResource $resource, private ScopeStats $stats)
    {
    }

    public function handle(Message $message, ProcessingContext $context): void
    {
        if ($message !== $this->message || $context !== $this->context || $this->resource->sequence !== $this->stats->handled + 1) {
            throw new \RuntimeException('Message identity or fresh resource ownership changed.');
        }
        ++$this->stats->handled;
    }
}

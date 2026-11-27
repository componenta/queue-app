<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Tests\Fixtures;

use Componenta\Queue\App\AsQueueHandler;
use Componenta\Queue\Message;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\ProcessingContext;

#[AsQueueHandler('discovered.first', 1)]
final class FirstDiscoveredHandler implements MessageHandlerInterface
{
    public function handle(Message $message, ProcessingContext $context): void
    {
    }
}

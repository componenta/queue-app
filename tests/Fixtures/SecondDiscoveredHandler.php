<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Tests\Fixtures;

use Componenta\Queue\App\AsQueueHandler;
use Componenta\Queue\Message;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\ProcessingContext;

#[AsQueueHandler('discovered.second', 2)]
final class SecondDiscoveredHandler implements MessageHandlerInterface
{
    public function handle(Message $message, ProcessingContext $context): void
    {
    }
}

<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Attribute;
use Componenta\Queue\MessageType;

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class AsQueueHandler
{
    public MessageType $type;

    public function __construct(string $type, int $schemaVersion)
    {
        $this->type = new MessageType($type, $schemaVersion);
    }
}

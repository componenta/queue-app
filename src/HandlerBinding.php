<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Componenta\Queue\MessageType;
use InvalidArgumentException;

final readonly class HandlerBinding
{
    public MessageType $type;

    public function __construct(string $type, int $schemaVersion, public string $serviceId)
    {
        $this->type = new MessageType($type, $schemaVersion);
        if (trim($serviceId) === '' || preg_match('//u', $serviceId) !== 1 || preg_match('/\p{Cc}/u', $serviceId) !== 0) {
            throw new InvalidArgumentException('A handler service ID must be non-empty UTF-8 without control characters.');
        }
    }
}

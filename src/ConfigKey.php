<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

final class ConfigKey
{
    public const string HANDLERS = 'queue.handlers';
    public const string DISCOVER_HANDLERS = 'queue.discover_handlers';
    public const string MESSAGE_DEPENDENCIES = 'queue.message_dependencies';
    public const string MESSAGE_LIMITS = 'queue.message_limits';
    public const string HANDLERS_ARTIFACT = 'queue.handlers';

    private function __construct()
    {
    }
}

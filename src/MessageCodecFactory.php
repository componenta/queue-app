<?php

declare(strict_types=1);

namespace Componenta\Queue\App;

use Componenta\Config\ContainerValue;
use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\MessageLimits;
use InvalidArgumentException;

final class MessageCodecFactory
{
    public function __invoke(ContainerValue $container): JsonMessageCodec
    {
        $limits = $container->config->get(ConfigKey::MESSAGE_LIMITS);
        if (!is_array($limits) || count($limits) !== 4
            || !is_int($limits['maxBodyBytes'] ?? null) || !is_int($limits['maxWireBytes'] ?? null)
            || !is_int($limits['maxHeaderBytes'] ?? null) || !is_int($limits['maxJsonDepth'] ?? null)) {
            throw new InvalidArgumentException('Queue message limits require exactly the four integer MessageLimits fields.');
        }
        return new JsonMessageCodec(new MessageLimits($limits['maxBodyBytes'], $limits['maxWireBytes'], $limits['maxHeaderBytes'], $limits['maxJsonDepth']));
    }
}

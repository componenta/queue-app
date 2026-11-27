<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Build;

use Componenta\App\Build\ApplicationBuilderInterface;
use Componenta\App\Build\BuildContext;
use Componenta\Queue\App\ConfigKey;
use Componenta\Queue\App\Internal\MapPayload;
use Componenta\Queue\App\Internal\SourceHandlers;

final readonly class HandlersBuilder implements ApplicationBuilderInterface
{
    /** @internal Constructed by HandlersBuilderFactory from App's fresh discovery source. */
    public function __construct(private SourceHandlers $source)
    {
    }

    #[\Override]
    public function build(BuildContext $build): void
    {
        $build->write(ConfigKey::HANDLERS_ARTIFACT, MapPayload::encode($this->source->map(), $this->source->settings));
    }
}

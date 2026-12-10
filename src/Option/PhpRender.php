<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

use MarkupCarve\Carve\EngineOptions as LegacyOptions;

/**
 * PHP host render switches outside the normative options table.
 */
final readonly class PhpRender
{
    public function __construct(public bool $xhtml = false, public bool $stripAuthoredStyle = false)
    {
    }

    /**
     * @internal Apply host-only flags after normative options validation.
     */
    public function apply(LegacyOptions $options): void
    {
        $options->xhtml = $this->xhtml;
        $options->stripAuthoredStyle = $this->stripAuthoredStyle;
    }
}

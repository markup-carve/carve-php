<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\EngineOptions as LegacyOptions;
use MarkupCarve\Carve\Generated\OptionArrays;

/**
 * A single allow or deny list of URL schemes (C2-H-128).
 */
final readonly class UrlPolicy
{
    /**
     * @param list<string>|null $allow
     * @param list<string>|null $deny
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function __construct(public ?array $allow = null, public ?array $deny = null)
    {
        if ($allow !== null && $deny !== null) {
            throw new CarveOptionError('urlPolicy', 'both a deny list and an allow list');
        }
        LegacyOptions::from(['urlPolicy' => (new OptionArrays())->urlPolicy($this)]);
    }
}

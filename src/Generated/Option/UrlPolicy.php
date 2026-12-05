<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Options as LegacyOptions;

/**
 * A single allow or deny list of URL schemes (C2-H-128).
 *
 * @internal
 */
final readonly class UrlPolicy
{
    /**
     * @param list<string>|null $allow
     * @param list<string>|null $deny
     */
    public function __construct(public ?array $allow = null, public ?array $deny = null)
    {
        if ($allow !== null && $deny !== null) {
            throw new OptionError('option urlPolicy: both a deny list and an allow list', path: '/urlPolicy');
        }
        LegacyOptions::from(['urlPolicy' => $this->toArray()]);
    }

    /** @return array{allow: list<string>}|array{deny: list<string>}|array{} */
    public function toArray(): array
    {
        if ($this->allow !== null) {
            return ['allow' => $this->allow];
        }

        return $this->deny === null ? [] : ['deny' => $this->deny];
    }
}

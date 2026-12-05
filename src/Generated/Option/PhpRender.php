<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * PHP host render switches outside the normative options table.
 *
 * @internal
 */
final readonly class PhpRender
{
    public function __construct(public bool $xhtml = false, public bool $stripAuthoredStyle = false)
    {
    }

    /** @return array{xhtml: bool, stripAuthoredStyle: bool} */
    public function toArray(): array
    {
        return ['xhtml' => $this->xhtml, 'stripAuthoredStyle' => $this->stripAuthoredStyle];
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * The text a resolver returned for an include, without its byte order mark.
 *
 * @internal
 */
final readonly class TypedIncludedFile
{
    public string $content;

    public int $bom;

    public function __construct(public string $text, public string $id)
    {
        $this->bom = str_starts_with($text, "\u{FEFF}") ? 3 : 0;
        $this->content = $this->bom === 0 ? $text : substr($text, 3);
    }
}

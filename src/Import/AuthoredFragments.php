<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Option\ImportFormat;

/**
 * The destinations of an import as its source has them, where the import rewrote their fragment to the id of a heading.
 *
 * @internal
 */
final class AuthoredFragments
{
    /**
     * @var array<string, string> By the path of the node in the imported tree.
     */
    public array $destinations = [];

    /**
     * The default import of a GFM file, which fills `$destinations`.
     */
    public function import(string $input): ImportResult
    {
        return SimpleGfm::importWhenDefault($input, true) ?? HubImporter::import($input, ImportFormat::Gfm, authored: $this);
    }

    /**
     * The destination `$href` of the node at `$path` as its source has it.
     */
    public function of(?string $path, string $href): string
    {
        return $this->destinations[$path ?? ''] ?? $href;
    }
}

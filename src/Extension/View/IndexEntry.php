<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Html\Typed\TypedViewScope;
use WeakMap;

/**
 * One index term: how it is shown (from its first use) and the ids of its uses.
 *
 * @internal
 */
final class IndexEntry
{
    /**
     * @var list<string>
     */
    public array $ids = [];

    /**
     * What the entry writes beside its text in the indexes of each file, by the definitions of the file.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Html\Typed\TypedViewScope, int>
     */
    private WeakMap $bytes;

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $display
     */
    public function __construct(public readonly array $display)
    {
        $this->bytes = new WeakMap();
    }

    /**
     * What the entry writes beside its text, read once for all indexes of a file.
     */
    public function bytes(TypedViewScope $file, IndexHeadings $headings, EngineOptions $options): int
    {
        return $this->bytes[$file] ??= (new IndexEntryCost($file, $headings, $options))->of($this->display);
    }
}

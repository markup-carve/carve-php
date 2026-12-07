<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;

/**
 * The document the cross-reference targets are read from, built at the first cross-reference that needs it
 * (TypedMarkdownSnippets::targets()).
 *
 * @internal
 */
final class TypedMarkdownTargets
{
    private ?Document $read = null;

    public function __construct(private TypedMarkdownSnippets $snippets, private Document $doc)
    {
    }

    public function document(): Document
    {
        return $this->read ??= $this->snippets->targets($this->doc);
    }
}

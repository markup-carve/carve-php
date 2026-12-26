<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

/**
 * What one walk over a document tells the text export before it writes.
 *
 * @internal
 */
final class TypedTextScan
{
    /**
     * The keys of the footnote definitions.
     *
     * @var array<string, true>
     */
    public array $footnotes = [];

    /**
     * The first definition of each abbreviation key among the document's blocks.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\AbbreviationDef>
     */
    public array $abbreviationDefs = [];

    /**
     * The tree holds an abbreviation definition, whose line depends on a second run.
     */
    public bool $abbreviations = false;

    public bool $snippetUses = false;

    /**
     * The tree holds an expanded include.
     */
    public bool $includes = false;

    /**
     * The tree holds a snippet definition, which the cross-reference targets skip.
     */
    public bool $snippetDefinitions = false;
}

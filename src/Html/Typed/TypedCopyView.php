<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownTargets;
use MarkupCarve\Carve\Export\Typed\TypedStandIns;

/**
 * C2-N-092: the engine expands snippets before it resolves, so each copy of a definition that holds a note mark is a
 * mark of its own, numbered where the copy stands (C2-H-087, C2-H-202). The readonly renderer writes such a document
 * from its expanded view, resolved again as the engine resolves it, while the copies stay well inside the budgets.
 *
 * @internal
 */
final class TypedCopyView
{
    /**
     * The authored node each node of the last view stands for, as the engine places a finding on a copy.
     */
    public ?TypedStandIns $standIns = null;

    /**
     * Under `roundtrip`, the carriers of the copies of the last view (C2-H-215).
     */
    public ?TypedCopyCarriers $carriers = null;

    /**
     * The file of each reference in the copies of the last view (C2-N-092).
     */
    public ?TypedCopyFiles $files = null;

    /**
     * The expanded view of `$doc` when a definition holds a note mark, or null for any other document or a view the
     * readonly expansion does not give as the engine does. `$reportsLosses` refuses a view where a use was refused.
     */
    public function view(Document $doc, Options $opts, bool $reportsLosses = false): ?Document
    {
        if (!$this->holdsNoteMarks($doc)) {
            return null;
        }
        $this->standIns = null;
        $refs = new TypedMarkdownCopyRefs($doc, $opts);
        $expander = new TypedMarkdownSnippets($doc, $refs);
        $expander->roundtrip = $opts->roundtrip;
        $refs->targets = new TypedMarkdownTargets($expander, $doc);
        $view = $expander->expand($doc);
        // A refused use is a finding the engine's pass reports, which this expansion does not.
        if ($expander->headingCopies || !$expander->withinHalfBudgets() || $reportsLosses && $expander->refused > 0) {
            return null;
        }
        foreach ($expander->definitions() as $definition) {
            foreach ((new NodeWalker($definition))->walk() as $node) {
                if ($node instanceof CitationGroup || $node instanceof Math || $node instanceof CaptionNumber) {
                    return null;
                }
            }
        }
        // The engine charges the copies to the render's derived-text budget first (C2-H-201), which this render does not.
        foreach ((new NodeWalker($view))->walk() as $node) {
            if ($node instanceof Abbreviation || $node instanceof Xref) {
                return null;
            }
        }

        $this->standIns = $expander->standIns();
        $this->carriers = $expander->carriers;
        $this->files = $expander->copyFiles();

        return $view;
    }

    private function holdsNoteMarks(Document $doc): bool
    {
        foreach ($doc->children as $child) {
            if (!$child instanceof SnippetDefinition) {
                continue;
            }
            foreach ((new NodeWalker($child))->walk() as $node) {
                if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
                    return true;
                }
            }
        }

        return false;
    }
}

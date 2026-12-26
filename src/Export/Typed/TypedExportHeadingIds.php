<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * ExportHeadingIds for a readonly tree (C2-H-022, C2-H-131): the `headingIds` value an export resolves it with, so a
 * reference resolves where its HTML resolves it.
 *
 * @internal
 */
final class TypedExportHeadingIds
{
    /**
     * @var array<\MarkupCarve\Carve\Option\HeadingIds>
     */
    private const SLUG_MODES = [
        HeadingIds::KeepCase,
        HeadingIds::Lower,
        HeadingIds::Ascii,
        HeadingIds::AsciiLower,
        HeadingIds::AsciiStrict,
        HeadingIds::AsciiStrictLower,
    ];

    /**
     * The value for the headings without an id, where the others keep theirs.
     */
    public ?HeadingIds $missing = null;

    /**
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes The quote glyphs of smart typography.
     */
    public function __construct(private ?array $quotes)
    {
    }

    /**
     * A resolved tree keeps the ids it holds; one with snippet uses regenerates them under the value its ids carry,
     * and a tree that was never resolved takes keep-case. A heading that the parse gave no id, since it stands in the
     * fallback of an extension node or in a note that only the caption of a list table refers to (C2-X-032), gets one
     * under `$missing`.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc The tree before snippet expansion.
     * @param \MarkupCarve\Carve\Option\HeadingIds|null $resolved The value its parse resolved it with.
     *
     * @return \MarkupCarve\Carve\Option\HeadingIds|null Null keeps the heading ids the tree holds.
     */
    public function of(Document $doc, ?HeadingIds $resolved): ?HeadingIds
    {
        $this->missing = null;
        if (!in_array(DocumentStage::ReferenceResolution, $doc->stages ?? [], true)) {
            return HeadingIds::KeepCase;
        }
        $snippetUses = false;
        $unread = false;
        $captionNote = false;
        $headings = [];
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof SnippetUse) {
                $snippetUses = true;
            } elseif ($node instanceof Heading && $node->attrs?->id === null) {
                $headings[] = $node;
            } elseif ($node instanceof BlockExtension) {
                $unread = $unread || $this->lacksIds($node->fallback);
                $captionNote = $captionNote || $this->refersToNote($node);
            }
        }
        $unread = $unread || ($captionNote && $this->anyLacksId($headings));
        if (!$snippetUses && !$unread) {
            return null;
        }
        $mode = $headings === [] ? HeadingIds::KeepCase : $this->carried($doc, $headings, $resolved, $unread);
        if ($snippetUses) {
            return $mode;
        }
        $this->missing = $mode;

        return null;
    }

    /**
     * Whether the caption of a list table holds a footnote reference.
     */
    private function refersToNote(BlockExtension $extension): bool
    {
        foreach ((new TypedListTableTitle())->caption($extension) as $inline) {
            foreach ($inline instanceof Node ? (new NodeWalker($inline))->walk() : [] as $node) {
                if ($node instanceof FootnoteRef) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a heading in `$blocks` has no id.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     */
    private function lacksIds(array $blocks): bool
    {
        foreach ($blocks as $block) {
            foreach ($block instanceof Node ? (new NodeWalker($block))->walk() : [] as $node) {
                if ($node instanceof Heading && $node->attrs?->id === null && $node->generatedId === null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     */
    private function anyLacksId(array $headings): bool
    {
        foreach ($headings as $heading) {
            if ($heading->generatedId === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     */
    private function anyOutsideNotes(Document $doc, array $headings): bool
    {
        $inNotes = [];
        foreach ((new NodeWalker($doc))->walk() as $node) {
            foreach ($node instanceof Footnote ? (new NodeWalker($node))->walk() : [] as $below) {
                $inNotes[spl_object_id($below)] = true;
            }
        }
        foreach ($headings as $heading) {
            if (!isset($inNotes[spl_object_id($heading)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings The headings without an authored id.
     * @param \MarkupCarve\Carve\Option\HeadingIds|null $resolved
     * @param bool $unread Whether the parse left headings without an id that the export writes.
     */
    private function carried(Document $doc, array $headings, ?HeadingIds $resolved, bool $unread): HeadingIds
    {
        $generated = array_values(array_filter($headings, static fn (Heading $heading): bool => $heading->generatedId !== null));
        if ($generated === []) {
            if (!$unread) {
                return HeadingIds::Off;
            }

            return $resolved ?? ($this->anyOutsideNotes($doc, $headings) ? HeadingIds::Off : HeadingIds::KeepCase);
        }
        // A tree edited after its resolve may no longer carry the value it was resolved with.
        if ($resolved !== null && $resolved !== HeadingIds::Off && $this->carries($generated, $resolved)) {
            return $resolved;
        }
        foreach (self::SLUG_MODES as $mode) {
            if ($this->carries($generated, $mode)) {
                return $mode;
            }
        }

        return HeadingIds::KeepCase;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings Headings with a generated id.
     * @param \MarkupCarve\Carve\Option\HeadingIds $mode
     */
    private function carries(array $headings, HeadingIds $mode): bool
    {
        $plain = new TypedPlainText(false, $this->quotes);
        foreach ($headings as $heading) {
            $id = (string)$heading->generatedId;
            $slug = Slug::of($plain->of($heading->children), $mode);
            // C2-H-024: the slug, or the slug with a numeric suffix.
            $suffixed = str_starts_with($id, $slug . '-') && preg_match('/^[1-9][0-9]*$/D', substr($id, strlen($slug) + 1)) === 1;
            if ($id !== $slug && !$suffixed) {
                return false;
            }
        }

        return true;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;

/**
 * The endnotes section of a readonly document, the output of NoteRenderer (C2-H-088 to C2-H-091).
 *
 * @internal
 */
final class TypedNoteRenderer
{
    public function __construct(private TypedHtmlRenderer $r, private TypedInlineRenderer $inline, private AttrWriter $aw)
    {
    }

    /**
     * C2-H-088 to C2-H-091: the endnotes after the document, in number order.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function section(TypedNotes $notes, int $depth = 0, ?Directive $titled = null): string
    {
        $pad = $this->r->pad($depth);
        $titleId = $titled === null ? null : $this->r->o->idPrefix . ($notes->titleId($titled) ?? throw new UnsupportedNode());
        $lines = [
            $titleId === null
            ? $pad . '<section role="doc-endnotes" aria-label="' . Escape::attr($this->r->o->label('endnotes')) . '">'
            : $pad . '<section role="doc-endnotes" aria-labelledby="' . Escape::attr($titleId) . '">',
        ];
        if ($titled !== null) {
            $lines[] = $pad . '  <p class="admonition-title" id="' . Escape::attr($titleId) . '">'
                . $this->inline->inlines($titled->title ?? []) . '</p>';
        }
        $lines[] = $pad . '  <hr' . ($this->r->o->xhtml ? ' />' : '>');
        $lines[] = $pad . '  <ol>';
        foreach ($notes->notes as $number => $note) {
            $lines[] = $this->note($notes, $number, $note, $depth + 2);
        }
        $lines[] = $pad . '  </ol>';
        $lines[] = $pad . '</section>';

        return implode("\n", $lines);
    }

    /**
     * The blocks of the placing directive, then the notes section in its place, titled by the directive's title, which
     * is numbered among the admonitions (C2-H-156). A labeled one takes the engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array<string>
     */
    public function place(Directive $directive, int $depth): array
    {
        $this->r->scanNotes();
        $notes = $this->inline->notes;
        if ($notes === null || $notes->notes === []) {
            // C2-H-158: with no section to place, the directive is a plain `<div class="footnotes">`.
            return [(string)$this->r->block($directive, $depth)];
        }
        if ($directive->groupLabel !== null) {
            throw new UnsupportedNode();
        }
        $out = $this->r->blocks($directive->children, $depth);
        $out[] = $this->section($notes, $depth, $directive->title === null ? null : $directive);

        return $out;
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function note(TypedNotes $notes, int $number, Footnote|InlineFootnote $note, int $depth): string
    {
        $id = $notes->noteIds[$number] ?? throw new UnsupportedNode();
        $back = $this->backlinks($notes->backlinks[$number] ?? []);
        $pad = $this->r->pad($depth);
        if ($note instanceof InlineFootnote) {
            $from = count($this->inline->longImages);
            $content = $this->commentsAndBreaks($note->children) ? '' : $this->inline->inlines($note->children);
            $lines = [$pad . '  <p>' . $content . $back . '</p>'];
            if ($from < count($this->inline->longImages)) {
                $images = $this->inline->takeLongImages($from);
                $description = $this->r->figures->withLongDescriptions(null, $images, $depth + 1);
                if ($description !== null) {
                    $lines[] = $description;
                }
            }
        } else {
            $lines = $this->noteBlocks($note->children, $depth, $back);
        }

        $structural = [['id', $id]];
        if ($this->r->o->roundtrip) {
            $structural[] = $note instanceof Footnote ? ['data-carve-footnote-label', $note->key] : ['data-carve-inline-footnote', null];
        }

        return $pad . '<li' . $this->aw->build($structural, null, null) . ">\n" . implode("\n", $lines) . "\n" . $pad . '</li>';
    }

    /**
     * C2-H-019: comments and the breaks between them write nothing.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $kids
     */
    private function commentsAndBreaks(array $kids): bool
    {
        $comment = false;
        foreach ($kids as $kid) {
            if ($kid instanceof Comment) {
                $comment = true;
            } elseif (!$kid instanceof SoftBreak && !$kid instanceof HardBreak) {
                return false;
            }
        }

        return $comment;
    }

    /**
     * C2-H-091: the backlinks go on the last block when it is a paragraph, and otherwise in a paragraph of their own.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $children
     * @param string $back
     * @param int $depth
     *
     * @return array<string>
     */
    private function noteBlocks(array $children, int $depth, string $back): array
    {
        // C2-N-075: the blocks of an expanded include stand in its place.
        $visible = array_values(array_filter($this->r->expanded($children), $this->r->visible(...)));
        $last = $this->host($visible);
        $hosted = $last instanceof Paragraph && $this->r->writesParagraph($last);
        // A block the profile degrades and an unexpanded include (C2-H-133) are written as paragraphs, so the last of
        // them takes the backlinks.
        $degraded = $last !== null && !$hosted && ($last instanceof IncludeNode || $this->r->degrade?->degrades($last) === true);
        $lines = [];
        foreach ($visible as $block) {
            $html = match (true) {
                $hosted && $last instanceof Paragraph && $block === $last => $this->backlinkParagraph($last, $depth + 1, $back),
                $block instanceof Paragraph && $block->caption === null => $this->r->paragraph($block, $depth + 1, false),
                default => $this->r->block($block, $depth + 1),
            };
            if ($block === $last && $degraded && $html !== null && str_ends_with($html, '</p>')) {
                $html = substr($html, 0, -4) . $back . '</p>';
                $hosted = true;
            }
            if ($html !== null) {
                $lines[] = $html;
            }
        }
        if (!$hosted) {
            $lines[] = $this->r->pad($depth) . '  <p>' . $back . '</p>';
        }

        return $lines;
    }

    /**
     * NoteRenderer::host(): the last block that writes something. A raw block of another format writes nothing
     * (C2-H-054) unless the profile degrades it into a paragraph, which an empty block does not write.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $visible
     */
    private function host(array $visible): ?BlockContent
    {
        for ($i = count($visible) - 1; $i >= 0; $i--) {
            $block = $visible[$i];
            if (!$block instanceof RawBlock) {
                return $block;
            }
            $renders = $this->r->degrade?->degrades($block) === true
                ? rtrim($block->value, "\n") !== ''
                : $block->format === 'html';
            if ($renders) {
                return $block;
            }
        }

        return null;
    }

    /**
     * @param array<string> $ids
     */
    private function backlinks(array $ids): string
    {
        $label = $this->r->o->label('footnoteBacklink');
        if (count($ids) === 1) {
            return '<a href="#' . Escape::attr($this->r->o->idPrefix . $ids[0]) . '" role="doc-backlink" aria-label="'
                . Escape::attr($label) . '">↩</a>';
        }
        $out = [];
        foreach ($ids as $k => $id) {
            $n = $k + 1;
            $out[] = '<a href="#' . Escape::attr($this->r->o->idPrefix . $id) . '" role="doc-backlink" aria-label="'
                . Escape::attr($label . ' ' . $n) . '">↩<sup>' . $n . '</sup></a>';
        }

        return implode(' ', $out);
    }

    /**
     * C2-H-091: the last paragraph of a note with the backlinks before its closing tag.
     */
    private function backlinkParagraph(Paragraph $node, int $depth, string $back): string
    {
        if (!$this->r->visible($node)) {
            return $this->r->pad($depth) . '<p>' . $back . '</p>';
        }

        $attrs = $this->r->paragraphAttrs($node, $this->inline->snippets?->paragraphCarriers($node) ?? '');
        $content = $this->inline->snippets?->copyContent($node) ?? $this->inline->inlines($node->children);

        return $this->r->pad($depth) . '<p' . $attrs . '>' . $content . $back . '</p>';
    }
}

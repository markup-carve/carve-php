<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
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
     */
    public function section(TypedNotes $notes): string
    {
        $lines = ['<section role="doc-endnotes" aria-label="' . Escape::attr($this->r->o->label('endnotes')) . '">'];
        $lines[] = '  <hr' . ($this->r->o->xhtml ? ' />' : '>');
        $lines[] = '  <ol>';
        foreach ($notes->notes as $number => $note) {
            $lines[] = $this->note($notes, $number, $note, 2);
        }
        $lines[] = '  </ol>';
        $lines[] = '</section>';

        return implode("\n", $lines);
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
            $content = $this->commentsAndBreaks($note->children) ? '' : $this->inline->inlines($note->children);
            $lines = [$pad . '  <p>' . $content . $back . '</p>'];
        } else {
            $lines = $this->noteBlocks($note->children, $depth, $back);
        }

        return $pad . '<li' . $this->aw->build([['id', $id]], null, null) . ">\n" . implode("\n", $lines) . "\n" . $pad . '</li>';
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
        $visible = array_values(array_filter($children, $this->r->visible(...)));
        $last = $visible === [] ? null : $visible[count($visible) - 1];
        $hosted = $last instanceof Paragraph && $last->caption === null;
        $lines = [];
        foreach ($visible as $block) {
            $html = match (true) {
                $hosted && $block === $last => $this->backlinkParagraph($last, $depth + 1, $back),
                $block instanceof Paragraph => $this->r->paragraph($block, $depth + 1, false),
                default => $this->r->block($block, $depth + 1),
            };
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
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function backlinkParagraph(Paragraph $node, int $depth, string $back): string
    {
        if ($node->caption !== null || $node->role !== null) {
            throw new UnsupportedNode();
        }
        if (!$this->r->visible($node)) {
            return $this->r->pad($depth) . '<p>' . $back . '</p>';
        }

        return $this->r->pad($depth) . '<p' . $this->r->attrs($node->attrs, $node->lang, $node->dir, style: ['align' => true]) . '>'
            . $this->inline->inlines($node->children) . $back . '</p>';
    }
}

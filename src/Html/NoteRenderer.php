<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * The footnote section (C2-H-089 to C2-H-094, C2-H-158, C2-H-169).
 *
 * @internal
 */
final class NoteRenderer
{
    public function __construct(private HtmlRenderer $r)
    {
    }

    /**
     * @param int $depth
     * @param \MarkupCarve\Carve\Node|null $directive The `::: footnotes` directive that places the section.
     *
     * @return string|null
     */
    public function section(int $depth, ?Node $directive): ?string
    {
        $state = $this->r->state;
        if ($state->notes === []) {
            return null;
        }
        $o = $this->r->o;
        $pad = $this->r->state->pad($depth);
        $titleId = $directive !== null ? $state->admonitionIds[spl_object_id($directive)] ?? null : null;
        $label = $titleId !== null ? ' aria-labelledby="' . Escape::attr($o->idPrefix . $titleId) . '"' : ' aria-label="'
            . Escape::attr($o->label('endnotes')) . '"';
        $lines = [$pad . '<section role="doc-endnotes"' . $label . '>'];
        if ($directive !== null) {
            foreach ($this->r->titleAndLabel($directive, $depth + 1, $titleId) as $line) {
                $lines[] = $line;
            }
        }
        $lines[] = $pad . '  <hr' . ($this->r->o->xhtml ? ' />' : '>');
        $lines[] = $pad . '  <ol>';
        foreach ($state->notes as $number => $note) {
            $lines[] = $this->note($number, $note, $depth + 2);
        }
        $lines[] = $pad . '  </ol>';
        $lines[] = $pad . '</section>';

        return implode("\n", $lines);
    }

    /**
     * @param int $number
     * @param \MarkupCarve\Carve\Node $note
     * @param int $depth
     *
     * @return string
     */
    private function note(int $number, Node $note, int $depth): string
    {
        $structural = [['id', $this->r->state->noteIds[$number]]];
        if ($this->r->o->roundtrip) {
            $structural[] = $note->type === 'footnote' ? [
                'data-carve-footnote-label',
                PlainText::str($note->f['key'] ?? ''),
            ] : ['data-carve-inline-footnote', null];
        }
        $back = $this->backlinks($number);
        $pad = $this->r->state->pad($depth);
        $lines = [];
        if ($note->type === 'inline_footnote') {
            $from = count($this->r->state->descriptions);
            $kids = $note->children ?? [];
            $content = self::commentsAndBreaks($kids) ? '' : $this->r->inline->leaf($kids, $depth + 2);
            $lines[] = $pad . '  <p>' . $content . $back . '</p>';
            if ($from < count($this->r->state->descriptions)) {
                $description = $this->r->withLongDescriptions(null, $from, $depth + 1);
                if ($description !== null) {
                    $lines[] = $description;
                }
            }
        } else {
            $lines = $this->blocks($note->children ?? [], $depth, $back);
        }

        return $pad . '<li' . $this->r->aw->build($structural, null, null) . ">\n" . implode("\n", $lines) . "\n" . $pad . '</li>';
    }

    /**
     * C2-H-019: one or more comments and nothing else but the breaks between them render nothing.
     *
     * @param array<\MarkupCarve\Carve\Node> $kids
     *
     * @return bool
     */
    private static function commentsAndBreaks(array $kids): bool
    {
        $comment = false;
        foreach ($kids as $kid) {
            if ($kid->type === 'comment') {
                $comment = true;
            } elseif ($kid->type !== 'soft_break' && $kid->type !== 'hard_break') {
                return false;
            }
        }

        return $comment;
    }

    /**
     * C2-H-091: the blocks of a note, the backlinks on the last block that renders something when it is written
     * as `<p>`, and otherwise in a paragraph of their own.
     *
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param int $depth
     * @param string $back
     *
     * @return array<string>
     */
    private function blocks(array $children, int $depth, string $back): array
    {
        // C2-N-075: the blocks of an expanded include stand in its place.
        foreach ($children as $child) {
            if ($child->kind === NodeType::IncludeNode) {
                $children = iterator_to_array($this->r->documentBlocks($children), false);

                break;
            }
        }
        $visible = $this->r->visibleOf($children);
        $last = $this->host($visible, $depth + 1);
        $endsWithParagraph = $last !== null && $this->r->writesParagraph($last);
        $profile = $this->r->profile;
        // A block the profile degrades and an unexpanded include (C2-H-133) are written as paragraphs, so the last of
        // them takes the backlinks.
        $degraded = $last !== null && !$endsWithParagraph
            && ($last->kind === NodeType::IncludeNode || $profile !== null && !$profile->allowsBlock($last, $depth + 1));
        $hosted = $endsWithParagraph;
        $lines = [];
        foreach ($visible as $block) {
            $html = $block === $last && $endsWithParagraph
                ? $this->r->paragraph($block, $depth + 1, false, $back)
                : ($block->type === 'paragraph' && !(($block->caption()) instanceof Node)
                    ? $this->r->paragraph($block, $depth + 1, false)
                    : $this->r->block($block, $depth + 1));
            if ($block === $last && $degraded && $html !== null && str_ends_with($html, '</p>')) {
                $html = substr($html, 0, -4) . $back . '</p>';
                $hosted = true;
            }
            if ($html !== null) {
                $lines[] = $html;
            }
        }
        if (!$hosted) {
            $lines[] = $this->r->state->pad($depth) . '  <p>' . $back . '</p>';
        }

        return $lines;
    }

    /**
     * The last block that renders something: a raw block of another format writes nothing (C2-H-054), unless
     * the profile degrades it into a paragraph, which an empty block does not write.
     *
     * @param array<\MarkupCarve\Carve\Node> $visible
     * @param int $depth
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private function host(array $visible, int $depth): ?Node
    {
        $profile = $this->r->profile;
        for ($i = count($visible) - 1; $i >= 0; $i--) {
            $block = $visible[$i];
            if ($block->type !== 'raw_block') {
                return $block;
            }
            $renders = $profile !== null && !$profile->allowsBlock($block, $depth)
                ? rtrim($block->value(), "\n") !== ''
                : PlainText::str($block->f['format'] ?? '') === 'html';
            if ($renders) {
                return $block;
            }
        }

        return null;
    }

    /**
     * C2-H-091.
     *
     * @param int $number
     *
     * @return string
     */
    private function backlinks(int $number): string
    {
        $ids = $this->r->state->backlinks[$number] ?? [];
        $label = $this->r->o->label('footnoteBacklink');
        if (count($ids) === 1) {
            $href = Escape::attr($this->r->o->idPrefix . $ids[0]);

            return '<a href="#' . $href . '" role="doc-backlink" aria-label="' . Escape::attr($label) . '">↩</a>';
        }
        $out = [];
        foreach ($ids as $k => $id) {
            $n = $k + 1;
            $href = Escape::attr($this->r->o->idPrefix . $id);
            $out[] = '<a href="#' . $href . '" role="doc-backlink" aria-label="' . Escape::attr($label . ' '
                . $n) . '">↩<sup>' . $n . '</sup></a>';
        }

        return implode(' ', $out);
    }
}

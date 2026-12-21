<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * HTML rendering methods for the mutable tree.
 *
 * @internal
 */
trait HeadingAndCodeHtml
{
    /**
     * C2-H-021, C2-H-022, C2-H-027, C2-H-028.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     * @param bool $inSection
     *
     * @return string
     */
    private function heading(Node $node, int $depth, bool $inSection): string
    {
        $f = $node->f;
        $level = is_int($f['level'] ?? null) ? max(1, $f['level']) : 1;
        $sourceLevel = $this->headingPolicy->sourceLevel($level);
        if (
            $level <= 6 && $this->state->sourceLines === null && !isset($f['attrs']) && !isset($f['lang']) && !isset($f['dir'])
            && ($inSection || !$this->o->roundtrip) && $sourceLevel === null
        ) {
            return $this->plainHeading($node, $level, $depth, $inSection);
        }
        $attrs = $node->attrs();
        $attrs = $attrs instanceof Attrs ? $attrs : null;
        $lang = is_string($node->f['lang'] ?? null) ? $node->f['lang'] : null;
        $id = $inSection ? '' : $this->headingElementId($node);
        $structural = $inSection ? [] : $this->idCarriers($node);
        $tag = $this->headingPolicy->tag($level);
        $structural = $this->headingPolicy->structural($structural, $level);
        $line = $this->line($node);
        $dir = AttrWriter::dirOf($node);
        $attr = $this->aw->build($structural, $id, $attrs, $lang, style: ['align' => true], sourceLine: $line, dir: $dir);

        return $this->state->pad($depth) . '<' . $tag . $attr . '>'
            . $this->inline->leaf($node->children ?? [], $depth + 1) . '</' . $tag . '>';
    }

    /**
     * What AttrWriter::build writes for a heading with no attributes and no carriers: at most the id.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $level
     * @param int $depth
     * @param bool $inSection
     *
     * @return string
     */
    private function plainHeading(Node $node, int $level, int $depth, bool $inSection): string
    {
        $id = $inSection ? null : $node->f['generatedId'] ?? null;
        $open = is_string($id) && $id !== ''
            ? '<h' . $level . ' id="' . Escape::attr($this->o->idPrefix . $id) . '">' : '<h' . $level . '>';

        return $this->state->pad($depth) . $open . $this->inline->inlines($node->children ?? [], $depth + 1) . '</h' . $level . '>';
    }

    /**
     * C2-H-047, C2-H-048.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private function codeBlock(Node $node): string
    {
        $structural = [];
        $attrs = $node->attrs();
        $title = $node->f['title'] ?? null;
        if (is_array($title) && !($attrs instanceof Attrs && $attrs->get('title') !== null)) {
            $structural[] = ['title', PlainText::of(PlainText::nodes($title), quotes: $this->o->textQuotes())];
        }
        if ($this->o->roundtrip && is_string($node->f['groupLabel'] ?? null)) {
            $structural[] = ['data-carve-label', $node->f['groupLabel']];
        }
        $syntax = $node->f['syntax'] ?? null;
        $class = is_string($syntax) && $syntax !== '' ? ' class="' . Escape::attr('language-' . $syntax) . '"' : '';

        return '<pre' . $this->attrs($node, [], [], $structural) . '><code' . $class . '>'
            . Escape::text($node->value()) . '</code></pre>';
    }

    /**
     * C2-H-050, C2-H-053, C2-H-054, C2-H-134.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string|null
     */
    private function rawBlock(Node $node, int $depth): ?string
    {
        $format = PlainText::str($node->f['format'] ?? '');
        $value = $node->value();
        if ($format !== 'html') {
            $this->log->loss('raw-format-dropped', 'warning', ['kind' => 'block', 'format' => $format, 'target' => 'HTML']);

            return null;
        }
        if ($this->o->rawHtml) {
            return str_ends_with($value, "\n") ? substr($value, 0, -1) : $value;
        }
        $this->log->escapedRaw = true;

        return $this->state->pad($depth) . '<pre' . $this->attrs($node) . '><code class="language-html">'
            . Escape::text($value) . '</code></pre>';
    }

    /**
     * C2-H-006, C2-H-041.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function quote(Node $node, int $depth): string
    {
        $open = '<blockquote' . $this->attrs($node) . '>';
        $visible = $this->visibleOf(iterator_to_array($this->documentBlocks($node->children ?? []), false));
        $body = new QuoteBody($this->state->pad($depth), fn (): bool => $this->singleQuoteChild($visible, $depth + 1));
        foreach ($visible as $child) {
            if ($this->profile !== null && !$this->profile->allowsBlock($child, $depth + 1)) {
                $body->degraded($this->profile->degradedParagraphs($child));

                continue;
            }
            $paragraph = self::paragraphLike($child) && !self::hasFigureCaption($child) && !$this->bareImage($child);
            $body->append($this->block($child, $depth + 1, $paragraph ? $body : null), $paragraph);
        }

        return $body->render($open);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $visible
     * @param int $depth
     */
    private function singleQuoteChild(array $visible, int $depth): bool
    {
        $count = 0;
        foreach ($visible as $child) {
            if ($this->profile !== null && !$this->profile->allowsBlock($child, $depth)) {
                if (!$this->profile->hasDegradedText($child)) {
                    continue;
                }
            } elseif (!$this->writesQuoteChild($child)) {
                continue;
            }
            if (++$count > 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return bool
     */
    private function allowed(Node $node, int $depth): bool
    {
        return $this->profile === null || $this->profile->allowsBlock($node, $depth);
    }

    private function writesQuoteChild(Node $child): bool
    {
        if ($child->type === NodeType::RawBlock->value) {
            return ($child->f['format'] ?? '') === 'html';
        }
        if ($child->type !== NodeType::BlockExtension->value || isset($this->o->rendered[Walk::key($child)])) {
            return true;
        }
        if ($child->attrs() !== null || isset($child->f['lang']) || isset($child->f['dir'])) {
            return true;
        }
        foreach (PlainText::nodes($child->f['fallback'] ?? []) as $block) {
            if (self::visible($block) && $this->writesQuoteChild($block)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-H-112, C2-H-138: the roundtrip carriers of a list.
     *
     * @param array<mixed> $marker
     * @param bool $ordered
     * @param bool $tight
     * @param array<\MarkupCarve\Carve\Node>|null $children
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private static function listCarriers(array $marker, bool $ordered, bool $tight, ?array $children): array
    {
        $out = [];
        $char = $marker['char'] ?? '-';
        if (!$ordered && is_string($char) && $char !== '-') {
            $out[] = ['data-marker', $char];
        }
        if ($tight) {
            $out[] = ['data-carve-tight', null];
        } elseif (count(array_filter($children ?? [], static fn (Node $item): bool => $item->type === 'list_item')) > 1) {
            $out[] = ['data-carve-loose', null];
        }

        return $out;
    }

    /**
     * C2-H-030, C2-H-031: `type`, `start` and `data-delim` of an ordered list.
     *
     * @param array<mixed> $marker
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private static function orderedAttributes(array $marker): array
    {
        $structural = [];
        $type = Tables::ORDERED_HTML_TYPE[PlainText::str($marker['style'] ?? '1')] ?? null;
        if ($type !== null) {
            $structural[] = ['type', $type];
        }
        $start = $marker['start'] ?? 1;
        if (is_int($start) && $start !== 1) {
            $structural[] = ['start', (string)$start];
        }
        $delim = Tables::ORDERED_DATA_DELIM[PlainText::str($marker['delimiter'] ?? '.')] ?? null;
        if ($delim !== null) {
            $structural[] = ['data-delim', $delim];
        }

        return $structural;
    }
}

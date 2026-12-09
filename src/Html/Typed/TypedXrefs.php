<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * The text of each cross-reference target, as RenderState collects it (C2-H-096, C2-H-097): every heading by its id,
 * and every numbered caption whose block carries an authored id, by label and number; a figure group's panels add a
 * letter. The first target of an id wins, in document order.
 *
 * @internal
 */
final class TypedXrefs
{
    use TypedChildren;

    /**
     * Heading targets keep their node until their text is asked for.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\Heading|string>
     */
    private array $text = [];

    /**
     * @var array<string, string>
     */
    private array $title = [];

    /**
     * @var array<string, string|null>
     */
    private array $html = [];

    private TypedPlainText $labels;

    private TypedResolution $resolution;

    /**
     * The tree, until the first lookup scans it.
     */
    private ?Document $unscanned;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param \MarkupCarve\Carve\Options $o
     * @param \MarkupCarve\Carve\Html\Typed\TypedPlainText $written
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution|null $resolution The heading ids and caption numbers of a
     * @param \MarkupCarve\Carve\Html\Typed\TypedExtensionView|null $extensionView
     *   changed view.
     */
    public function __construct(
        Document $doc,
        private Options $o,
        private TypedPlainText $written,
        ?TypedResolution $resolution = null,
        ?TypedExtensionView $extensionView = null,
    ) {
        $this->extensionView = $extensionView;
        $this->resolution = $resolution ?? new TypedResolution();
        $this->labels = new TypedPlainText(false, $o->smartTypography ? $o->quotes : null, $o->symbols, $this->resolution);
        $this->unscanned = $doc;
    }

    /**
     * The escaped text of a target, or null for an id no target has.
     */
    public function html(string $key, string $display): ?string
    {
        $id = Resolver::nfc($key);
        $cache = $display === '' ? $id : $id . "\0" . $display;
        if (!array_key_exists($cache, $this->html)) {
            $text = $this->text($id, $display);
            $this->html[$cache] = $text === null ? null : Escape::text($text);
        }

        return $this->html[$cache];
    }

    /**
     * The plain text of a target, or null for an id no target has.
     */
    public function plain(string $key, string $display = ''): ?string
    {
        return $this->text(Resolver::nfc($key), $display);
    }

    private function text(string $id, string $display): ?string
    {
        if ($this->unscanned !== null) {
            $doc = $this->unscanned;
            $this->unscanned = null;
            $this->scan($doc->children);
        }
        $text = $this->text[$id] ?? null;
        if ($text instanceof Heading) {
            $text = $this->text[$id] = $this->written->of($text->children);
        }
        if ($display === '' || $text === null || !isset($this->title[$id])) {
            return $text;
        }
        $title = $this->title[$id];

        return match ($display) {
            'title' => $title,
            'full' => $title === '' ? $text : $text . ': ' . $title,
            default => $text,
        };
    }

    /**
     * @param array<object> $nodes
     */
    private function scan(array $nodes): void
    {
        foreach ($nodes as $node) {
            [$attrs, $children] = $this->childrenOf($node);
            if ($node instanceof Heading) {
                $id = $attrs->id ?? $this->resolution->headingId($node);
                if ($id !== null) {
                    $this->text[Resolver::nfc($id)] ??= $node;
                }
            } elseif ($node instanceof FigureGroup || ($attrs !== null && $this->captionOf($node) !== null)) {
                $this->captioned($node, $attrs?->id);
            }
            if ($node instanceof Table) {
                $this->scan($node->columns);
            }
            $this->scan($children);
        }
    }

    private function captionOf(object $node): ?Caption
    {
        if ($node instanceof BlockExtension) {
            // `ClaimedFence::caption()`: the caption of the claimed fence names the extension node.
            return $this->extensionView?->captionedFence($node)?->caption;
        }

        return $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote || $node instanceof Table
            || $node instanceof FigureGroup ? $node->caption : null;
    }

    /**
     * RenderState::authoredTarget(): a numbered caption names its block `Label N`, and the panels of a group `Label Na`.
     */
    private function captioned(object $node, ?string $id): void
    {
        $caption = $this->captionOf($node);
        $mark = $caption === null ? null : $this->mark($caption);
        if ($caption === null || $mark === null) {
            return;
        }
        [$number, $label] = $mark;
        $text = ltrim(rtrim($this->labels->of($label), " \t\n\r\u{00A0}") . ' ' . $number);
        if ($id !== null) {
            $this->target($id, $text, $caption);
        }
        if (!$node instanceof FigureGroup) {
            return;
        }
        $index = 0;
        foreach ($node->children as $child) {
            $panel = $child instanceof Table ? $child : $this->captionOf($child);
            if ($panel === null) {
                continue;
            }
            $index++;
            $own = $child instanceof Table || $child instanceof Paragraph || $child instanceof CodeBlock || $child instanceof BlockQuote
                || $child instanceof BlockExtension ? $child->attrs?->id : null;
            if ($own !== null) {
                $this->target($own, $text . $this->letter($index), $child instanceof Table ? $child->caption : $panel);
            }
        }
    }

    private function target(string $id, string $text, ?Caption $caption): void
    {
        $key = Resolver::nfc($id);
        if (isset($this->text[$key])) {
            return;
        }
        $this->text[$key] = $text;
        if ($this->o->xrefDisplay) {
            $this->title[$key] = $caption === null ? '' : $this->title($caption);
        }
    }

    /**
     * Resolver::captionMark(): the first caption number in the top-level inlines of the caption, and the label before it.
     *
     * @return array{0: int, 1: array<\MarkupCarve\Carve\Ast\InlineContent>}|null
     */
    private function mark(Caption $caption): ?array
    {
        foreach ($caption->children as $block) {
            $before = [];
            foreach ($block instanceof Paragraph || $block instanceof Heading ? $block->children : [] as $inline) {
                if ($inline instanceof CaptionNumber) {
                    $number = $this->resolution->captionNumber($inline);

                    return $number === null ? null : [$number, $before];
                }
                $before[] = $inline;
            }
        }

        return null;
    }

    /**
     * RenderState::captionTitle(): the caption text after its number, the punctuation after the number dropped, with the
     * blocks before and after it.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function title(Caption $caption): string
    {
        $blocks = [];
        foreach ($caption->children as $block) {
            $blocks[] = $block instanceof Paragraph ? $block : throw new UnsupportedNode();
        }
        foreach ($blocks as $at => $block) {
            foreach ($block->children as $i => $inline) {
                if ($inline instanceof CaptionNumber) {
                    $tail = $this->written->of(array_slice($block->children, $i + 1));
                    $tail = preg_replace('/^\s*(?:(?![@#])[\p{Pd}\p{Po}])+\s*|^\s+/u', '', $tail) ?? $tail;
                    $parts = [$this->blocksText(array_slice($blocks, 0, $at)), $tail, $this->blocksText(array_slice($blocks, $at + 1))];

                    return implode(' ', array_filter($parts, static fn (string $part): bool => $part !== ''));
                }
            }
        }

        return $this->blocksText($blocks);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Generated\Paragraph> $blocks
     */
    private function blocksText(array $blocks): string
    {
        return implode(' ', array_map(fn (Paragraph $block): string => $this->written->of($block->children), $blocks));
    }

    private function letter(int $index): string
    {
        $out = '';
        while ($index > 0) {
            $index--;
            $out = chr(97 + $index % 26) . $out;
            $index = intdiv($index, 26);
        }

        return $out;
    }
}

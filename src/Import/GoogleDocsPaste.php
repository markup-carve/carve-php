<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Read Google Docs effective font styles before generic HTML mapping (C2-M-102).
 *
 * @internal
 */
final class GoogleDocsPaste
{
    /**
     * @var list<string>
     */
    private const TABLE_BOUNDARIES = ['tbody', 'thead', 'tfoot', 'tr', 'td', 'th', 'colgroup', 'col'];

    private readonly PasteStyles $styles;

    public function __construct()
    {
        $this->styles = new PasteStyles();
    }

    public function apply(HtmlNode $root): void
    {
        $this->replaceChildren($root, $this->finish($this->children($root, new GoogleDocsStyleState())));
    }

    /**
     * @return array<\MarkupCarve\Carve\Import\GoogleDocsRun>
     */
    private function children(HtmlNode $parent, GoogleDocsStyleState $state): array
    {
        $runs = [];
        foreach ($parent->children as $child) {
            array_push($runs, ...$this->node($child, $state));
        }

        return $runs;
    }

    /**
     * @return array<\MarkupCarve\Carve\Import\GoogleDocsRun>
     */
    private function node(HtmlNode $node, GoogleDocsStyleState $inherited): array
    {
        if (!$node->isElement()) {
            return [new GoogleDocsRun($node, $inherited->bold, $inherited->italic)];
        }
        if ($node->name === 'b' && str_starts_with($node->attr('id') ?? '', 'docs-internal-guid-')) {
            return $this->children($node, $inherited);
        }
        $semanticBold = $node->name === 'strong' || $node->name === 'b';
        $semanticItalic = $node->name === 'em' || $node->name === 'i';
        $semanticSpan = $node->name === 'span' && !$inherited->bold && !$inherited->italic
            && ($this->boldWeight(strtolower($this->styles->last($node, 'font-weight') ?? ''))
                || strtolower($this->styles->last($node, 'font-style') ?? '') === 'italic');
        $state = $this->style($node, new GoogleDocsStyleState(
            $inherited->bold || $semanticBold,
            $inherited->italic || $semanticItalic,
            $inherited->unmappedWeight,
            $inherited->unmappedStyle,
        ));
        if (Elements::isBlock($node) || in_array($node->name, self::TABLE_BOUNDARIES, true)) {
            $this->replaceChildren($node, $this->finish($this->children($node, $state)));

            return [new GoogleDocsRun($node, false, false)];
        }
        if ($semanticBold || $semanticItalic) {
            $parent = $node->parent;
            if (
                $node->name === 'strong' && $parent !== null && $parent->name === 'span'
                && preg_match('/^(mention|tag)(?:\\s|$)/', $parent->attr('class') ?? '') === 1
            ) {
                return $this->inline($node, $state, $inherited, false);
            }
            if ($node->attrs === []) {
                return $this->children($node, $state);
            }
        }
        if ($node->name === 'span' && $node->attrs === []) {
            return $this->children($node, $state);
        }

        return $this->inline($node, $state, $inherited, $semanticSpan);
    }

    private function style(HtmlNode $node, GoogleDocsStyleState $inherited): GoogleDocsStyleState
    {
        $weight = strtolower($this->styles->last($node, 'font-weight') ?? '');
        $fontStyle = strtolower($this->styles->last($node, 'font-style') ?? '');
        $fontShorthand = $this->styles->last($node, 'font') !== null;
        if ($node->name !== 'span') {
            return new GoogleDocsStyleState(
                $inherited->bold,
                $inherited->italic,
                $inherited->unmappedWeight || $weight !== '' || $fontShorthand,
                $inherited->unmappedStyle || $fontStyle !== '' || $fontShorthand,
            );
        }
        $bold = $this->boldWeight($weight) ? true : ($this->normalWeight($weight) ? false : $inherited->bold);
        $italic = $fontStyle === 'italic' ? true : ($fontStyle === 'normal' ? false : $inherited->italic);
        $unmappedWeight = $inherited->unmappedWeight || $fontShorthand
            || ($weight !== '' && !$this->boldWeight($weight) && !$this->normalWeight($weight));
        $unmappedStyle = $inherited->unmappedStyle || $fontShorthand
            || ($fontStyle !== '' && $fontStyle !== 'italic' && $fontStyle !== 'normal');
        $consumeWeight = !$unmappedWeight && ($this->boldWeight($weight) || $this->normalWeight($weight));
        $consumeStyle = !$unmappedStyle && ($fontStyle === 'italic' || $fontStyle === 'normal');
        $this->styles->filter($node, static fn (string $key): bool => ($key === 'font-weight' && $consumeWeight)
            || ($key === 'font-style' && $consumeStyle));

        return new GoogleDocsStyleState(
            $bold,
            $italic,
            $unmappedWeight,
            $unmappedStyle,
        );
    }

    /**
     * @return array<\MarkupCarve\Carve\Import\GoogleDocsRun>
     */
    private function inline(
        HtmlNode $node,
        GoogleDocsStyleState $state,
        GoogleDocsStyleState $inherited,
        bool $semanticSpan,
    ): array {
        $runs = $this->children($node, $state);
        if ($runs === []) {
            return [new GoogleDocsRun($node, $state->bold, $state->italic)];
        }
        $first = $runs[0];
        $uniform = true;
        foreach ($runs as $run) {
            $uniform = $uniform && $run->bold === $first->bold && $run->italic === $first->italic;
        }
        if (!$uniform) {
            if (in_array($node->name, ['strong', 'b', 'em', 'i'], true)) {
                $node->name = 'span';
            }
            $this->replaceChildren($node, $this->finish($runs));

            return [new GoogleDocsRun($node, false, false)];
        }
        $this->replaceChildren($node, array_map(static fn (GoogleDocsRun $run): HtmlNode => $run->node, $runs));
        if (in_array($node->name, ['strong', 'b', 'em', 'i'], true)) {
            if (
                ($first->bold === false && in_array($node->name, ['strong', 'b'], true))
                || ($first->italic === false && in_array($node->name, ['em', 'i'], true))
            ) {
                $node->name = 'span';

                return [new GoogleDocsRun($node, $first->bold, $first->italic)];
            }

            return [
                new GoogleDocsRun(
                    $node,
                    $first->bold && !in_array($node->name, ['strong', 'b'], true),
                    $first->italic && !in_array($node->name, ['em', 'i'], true),
                ),
            ];
        }
        if ($semanticSpan && ($first->bold || $first->italic)) {
            $node->name = $first->bold ? 'strong' : 'em';
            if ($first->bold && $first->italic) {
                $this->replaceChildren($node, [$this->element('em', $node->children)]);
            }

            return [new GoogleDocsRun($node, false, false)];
        }
        if ($node->name === 'a' && (($first->bold && !$inherited->bold) || ($first->italic && !$inherited->italic))) {
            $this->replaceChildren($node, $this->finish($runs));

            return [new GoogleDocsRun($node, false, false)];
        }

        return [new GoogleDocsRun($node, $first->bold, $first->italic)];
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\GoogleDocsRun> $runs
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function finish(array $runs): array
    {
        $output = [];
        $pending = [];
        $bold = false;
        $italic = false;
        foreach ($runs as $run) {
            if ($pending !== [] && ($run->bold !== $bold || $run->italic !== $italic)) {
                array_push($output, ...$this->wrap($pending, $bold, $italic));
                $pending = [];
            }
            $bold = $run->bold;
            $italic = $run->italic;
            $pending[] = $run->node;
        }
        array_push($output, ...$this->wrap($pending, $bold, $italic));

        return $output;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     * @param bool $italic
     * @param bool $bold
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function wrap(array $children, bool $bold, bool $italic): array
    {
        if ($children === []) {
            return [];
        }
        $inner = $italic ? [$this->element('em', $children)] : $children;

        return $bold ? [$this->element('strong', $inner)] : $inner;
    }

    /**
     * A CSS number without a minus sign, or NAN.
     */
    private function numericWeight(string $weight): float
    {
        return preg_match('/^\+?(?:\d+|\d*\.\d+)(?:e[+-]?\d+)?$/D', $weight) === 1 ? (float)$weight : NAN;
    }

    private function boldWeight(string $weight): bool
    {
        return $weight === 'bold' || $this->numericWeight($weight) >= 600;
    }

    private function normalWeight(string $weight): bool
    {
        return $weight === 'normal' || $this->numericWeight($weight) < 600;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     */
    private function replaceChildren(HtmlNode $parent, array $children): void
    {
        $parent->children = $children;
        foreach ($children as $child) {
            $child->parent = $parent;
        }
    }

    /**
     * @param string $name
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     */
    private function element(string $name, array $children): HtmlNode
    {
        $node = new HtmlNode(HtmlNode::ELEMENT, $name);
        $this->replaceChildren($node, $children);

        return $node;
    }
}

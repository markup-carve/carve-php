<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use WeakMap;

/**
 * Read the Google Docs clipboard carrier and effective span styles before generic HTML mapping (C2-M-102).
 *
 * @internal
 */
final class GoogleDocsPaste
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, bool>
     */
    private WeakMap $normalOverrides;

    public function __construct()
    {
        $this->normalOverrides = new WeakMap();
    }

    public function apply(HtmlNode $root): void
    {
        $this->visit($root);
    }

    private function visit(HtmlNode $parent): void
    {
        $output = [];
        foreach ($parent->children as $child) {
            if (!$child->isElement()) {
                $output[] = $child;

                continue;
            }
            $this->visit($child);
            $id = $child->attr('id');
            if ($child->name === 'b' && $id !== null && str_starts_with($id, 'docs-internal-guid-')) {
                array_push($output, ...$child->children);
            } elseif ($child->name === 'span') {
                array_push($output, ...$this->span($child));
            } else {
                $output[] = $child;
            }
        }
        WordPaste::replaceChildren($parent, $output);
    }

    /**
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function span(HtmlNode $node): array
    {
        $weight = strtolower(PasteStyles::last($node, 'font-weight') ?? '');
        $italic = strtolower(PasteStyles::last($node, 'font-style') ?? '') === 'italic';
        $bold = $weight === 'bold' || (ctype_digit($weight) && (int)$weight >= 600);
        if (!$bold && !$italic) {
            return [$node];
        }
        if ($this->normalWeight($weight)) {
            $this->normalOverrides[$node] = true;
        }
        PasteStyles::filter($node, static fn (string $key): bool => $key === 'font-weight' || $key === 'font-style');
        $parts = $bold ? $this->splitBold($node, $italic) : null;
        if ($parts !== null) {
            if ($node->attrs === []) {
                return $parts;
            }
            WordPaste::replaceChildren($node, $parts);

            return [$node];
        }
        $node->name = $bold ? 'strong' : 'em';
        if ($bold && $italic) {
            $inner = new HtmlNode(HtmlNode::ELEMENT, 'em');
            WordPaste::replaceChildren($inner, $node->children);
            WordPaste::replaceChildren($node, [$inner]);
        }

        return [$node];
    }

    /**
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>|null
     */
    private function splitBold(HtmlNode $node, bool $italic): ?array
    {
        $hasNormal = false;
        foreach ($node->children as $child) {
            $hasNormal = $hasNormal || $this->isNormalChild($child);
        }
        if (!$hasNormal) {
            return null;
        }
        $output = [];
        $pending = [];
        foreach ($node->children as $child) {
            if (!$this->isNormalChild($child)) {
                $pending[] = $child;

                continue;
            }
            $this->flushBold($output, $pending, $italic);
            PasteStyles::filter($child, static fn (string $key): bool => $key === 'font-weight');
            $normal = $child->name === 'span' && $child->attrs === [] ? $child->children : [$child];
            if ($italic) {
                $output[] = self::element('em', $normal);
            } else {
                array_push($output, ...$normal);
            }
        }
        $this->flushBold($output, $pending, $italic);

        return $output;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $output
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $pending
     * @param bool $italic
     */
    private function flushBold(array &$output, array &$pending, bool $italic): void
    {
        if ($pending === []) {
            return;
        }
        $output[] = self::element('strong', $italic ? [self::element('em', $pending)] : $pending);
        $pending = [];
    }

    private function isNormalChild(HtmlNode $child): bool
    {
        if (!$child->isElement()) {
            return false;
        }
        if (isset($this->normalOverrides[$child])) {
            return true;
        }

        return $child->name === 'span' && $this->normalWeight(strtolower(PasteStyles::last($child, 'font-weight') ?? ''));
    }

    private function normalWeight(string $weight): bool
    {
        return $weight === 'normal' || ($weight !== '' && ctype_digit($weight) && (int)$weight < 600);
    }

    /**
     * @param string $name
@param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     */
    private static function element(string $name, array $children): HtmlNode
    {
        $node = new HtmlNode(HtmlNode::ELEMENT, $name);
        WordPaste::replaceChildren($node, $children);

        return $node;
    }
}

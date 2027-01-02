<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Normalize Word clipboard decoration and lists before generic HTML mapping (C2-M-102).
 *
 * @internal
 */
final class WordPaste
{
    private readonly PasteStyles $styles;

    private readonly WordPasteMarkers $markers;

    public function __construct()
    {
        $this->styles = new PasteStyles();
        $this->markers = new WordPasteMarkers($this->styles);
    }

    public function apply(HtmlNode $root, bool $rawHtml): void
    {
        $this->visit($root, $rawHtml);
    }

    /**
     * C2-M-102: a clipboard fragment, or an input with a Word list paragraph.
     */
    public function isClipboard(HtmlNode $root): bool
    {
        $pending = $root->children;
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->isComment() && str_contains($node->name, 'StartFragment')) {
                return true;
            }
            if ($node->isElement()) {
                if (
                    ($node->name === 'p' || preg_match('/^h[1-6]$/', $node->name) === 1)
                    && $this->styles->last($node, 'mso-list') !== null
                ) {
                    return true;
                }
                array_push($pending, ...$node->children);
            }
        }

        return false;
    }

    /**
     * Whether `apply` makes a list item of the paragraph.
     */
    public function isItem(HtmlNode $node): bool
    {
        return $this->markers->item($node) !== null;
    }

    private function visit(HtmlNode $parent, bool $rawHtml): void
    {
        $children = $parent->children;
        $items = array_map($this->markers->item(...), $children);
        $following = array_fill(0, count($children), null);
        $next = [];
        for ($at = count($children) - 1; $at >= 0; $at--) {
            $item = $items[$at];
            if ($item !== null) {
                $key = $item->key . ':' . $item->level;
                $following[$at] = $next[$key] ?? null;
                $next[$key] = $item;
            } elseif (!$children[$at]->isBlank() && !($children[$at]->isComment() && !$rawHtml)) {
                $next = [];
            }
        }
        $run = new WordPasteRun($rawHtml, $this, $this->markers);
        foreach ($children as $at => $child) {
            $run->add($child, $items[$at], $following[$at]);
        }
        $this->replaceChildren($parent, $run->output);
        foreach ($parent->children as $child) {
            if ($child->isElement()) {
                $this->cleanAttrs($child);
                $this->visit($child, $rawHtml);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
@param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     */
    public function replaceChildren(HtmlNode $parent, array $children): void
    {
        $parent->children = $children;
        foreach ($children as $child) {
            $child->parent = $parent;
        }
    }

    public function cleanAttrs(HtmlNode $node): void
    {
        $classes = array_values(array_filter($node->classes(), static fn (string $name): bool => preg_match('/^Mso/i', $name) !== 1));
        if ($node->has('class')) {
            if ($classes === []) {
                unset($node->attrs['class']);
            } else {
                $node->attrs['class'] = implode(' ', $classes);
            }
        }
        $this->styles->filter($node, static fn (string $name): bool => str_starts_with($name, 'mso-'));
    }

    public function dropMarker(HtmlNode $parent): bool
    {
        $generated = false;
        $removed = false;
        $kept = [];
        foreach ($parent->children as $child) {
            $start = $child->isComment() ? stripos($child->name, '[if !supportLists]') : false;
            if ($start !== false) {
                // A browser keeps a region that no browser shows as one comment, its end included.
                $generated = $generated || stripos($child->name, '[endif]', $start) === false;
                $removed = true;

                continue;
            }
            if ($child->isComment() && preg_match('/\[endif\]/i', $child->name) === 1) {
                $generated = false;
                $removed = true;

                continue;
            }
            if ($generated) {
                $removed = true;

                continue;
            }
            if ($child->isElement()) {
                if (strtolower($this->styles->last($child, 'mso-list') ?? '') === 'ignore') {
                    $removed = true;

                    continue;
                }
                $childRemoved = $this->dropMarker($child);
                if (
                    $child->name === 'span' && $child->children === [] && $childRemoved
                    && !$child->has('id') && !$child->has('name')
                ) {
                    $removed = true;

                    continue;
                }
                $removed = $removed || $childRemoved;
            }
            $kept[] = $child;
        }
        $this->replaceChildren($parent, $kept);

        return $removed;
    }
}

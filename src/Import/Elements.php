<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Generated\ImportTables;

/**
 * The table "Elements" (C2-M-056, C2-M-057) and the raw content of C2-M-065 to C2-M-067.
 *
 * @internal
 */
final class Elements
{
    /**
     * C2-M-011, C2-M-012: the elements whose node is a block; the head elements are dropped wherever they stand.
     *
     * @var array<string, true>
     */
    private const BLOCKS = [
        'p' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'h4' => true,
        'h5' => true,
        'h6' => true,
        'hr' => true,
        'blockquote' => true,
        'section' => true,
        'div' => true,
        'ul' => true,
        'ol' => true,
        'menu' => true,
        'dl' => true,
        'pre' => true,
        'table' => true,
        'figure' => true,
        'aside' => true,
        'li' => true,
        'dt' => true,
        'dd' => true,
        'caption' => true,
        'figcaption' => true,
        'summary' => true,
        'legend' => true,
        'html' => true,
        'body' => true,
        'head' => true,
        'title' => true,
        'meta' => true,
        'link' => true,
        'base' => true,
    ];

    /**
     * C2-M-058: the elements whose counterpart needs a parent element.
     *
     * @var array<string, array<string>>
     */
    private const NEEDS_PARENT = [
        'li' => ['ul', 'ol', 'menu'],
        'dt' => ['dl', 'div'],
        'dd' => ['dl', 'div'],
        'caption' => ['table'],
        'figcaption' => ['figure'],
        'summary' => ['details'],
        'legend' => ['fieldset'],
    ];

    /**
     * @var array<string, true>
     */
    private const RAW_TEXT = [
        'style' => true,
        'script' => true,
        'xmp' => true,
        'iframe' => true,
        'noembed' => true,
        'noframes' => true,
        'plaintext' => true,
        'noscript' => true,
    ];

    /**
     * An element of the SVG or MathML namespace is read by the row `*` unless it is `<svg>` or `<math>`.
     */
    public static function treatment(HtmlNode $node): string
    {
        if ($node->foreign && $node->name !== 'svg' && $node->name !== 'math') {
            return ImportTables::ELEMENTS['*'];
        }

        return ImportTables::ELEMENTS[$node->name] ?? ImportTables::ELEMENTS['*'];
    }

    public static function isBlock(HtmlNode $node): bool
    {
        return (!$node->foreign && isset(self::BLOCKS[$node->name])) || self::treatment($node) === 'div';
    }

    public static function isOrphan(HtmlNode $node): bool
    {
        $parents = self::NEEDS_PARENT[$node->name] ?? null;
        if ($parents === null || $node->foreign) {
            return false;
        }
        $parent = $node->parent;
        if ($parent === null || !$parent->isElement() || !in_array($parent->name, $parents, true)) {
            return true;
        }

        // C2-M-036: a term or description stands in a `<dl>` or in a `<div>` group of one.
        return $parent->name === 'div' && $parent->parent?->name !== 'dl';
    }

    /**
     * C2-H-186: a span whose `data-carve-raw` is read: a raw format name, only text inside and no other attribute.
     */
    public static function isRawSpan(HtmlNode $node): bool
    {
        $format = $node->attr('data-carve-raw');
        if (!$node->isElement('span') || $format === null || !self::isRawFormat($format) || count($node->attrs) !== 1) {
            return false;
        }
        foreach ($node->children as $child) {
            if (!$child->isText()) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-B-225: an ASCII letter, then ASCII letters, digits, `_` and `-`.
     */
    public static function isRawFormat(string $value): bool
    {
        return preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $value) === 1;
    }

    /**
     * Exception C2-M-013: a run of only images, whitespace and comments, holding at least one image. An `unwrap` element
     * stands for its children and a `drop` element counts as nothing (C2-M-056), so a `<picture>` is its `<img>`.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     *
     * @return bool
     */
    public static function isImageRun(array $nodes): bool
    {
        return (self::runImages($nodes) ?? 0) > 0;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     *
     * @return int|null
     */
    private static function runImages(array $nodes): ?int
    {
        $images = 0;
        foreach ($nodes as $node) {
            if ($node->isBlank() || $node->isComment()) {
                continue;
            }
            if (!$node->isElement()) {
                return null;
            }
            if ($node->isElement('img')) {
                $images++;
            } elseif (self::treatment($node) === 'unwrap') {
                $inner = self::runImages($node->children);
                if ($inner === null) {
                    return null;
                }
                $images += $inner;
            } elseif (self::treatment($node) !== 'drop') {
                return null;
            }
        }

        return $images;
    }

    /**
     * C2-M-065: a comment or a raw element, which a run of nothing else reads as a raw block. A raw span is inline (C2-H-186).
     */
    public static function isRaw(HtmlNode $node): bool
    {
        return $node->isComment() || ($node->isElement() && self::treatment($node) === 'raw');
    }

    /**
     * C2-M-066: with `rawHtml` off a comment, a raw element or a raw span is dropped with its content, and reported.
     */
    public static function keepsRaw(HtmlNode $node, ImportContext $context): bool
    {
        if ($node->isElement() && $node->has('data-carve-frontmatter') && !$context->templates->offsetExists($node)) {
            $context->ignoredCarrier($node, 'data-carve-frontmatter', 'a template is read only at the top level of the flow');
        }
        if ($context->rawHtml) {
            return true;
        }
        $context->report($node, 'import-element-dropped', 'Raw content dropped with rawHtml off');

        return false;
    }

    /**
     * C2-M-030, C2-M-066: code keeps ordinary descendant text, but raw descendants follow normal HTML treatment.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     * @param string $lineBreak What a `<br>` reads as: a line feed in `<pre>`, a space in a code span (C2-M-022).
     */
    public static function codeValue(HtmlNode $node, ImportContext $context, string $lineBreak): string
    {
        $value = '';
        // Each entry is a node and whether it stands in raw content that is kept, whose text is read without reports.
        $pending = [[$node, false]];
        while ($pending !== []) {
            [$next, $kept] = array_pop($pending);
            if ($next->isText()) {
                $value .= $next->name;
            } elseif ($next->isElement('br')) {
                $value .= $lineBreak;
            } elseif ($next->isElement() || $next->isComment()) {
                $raw = !$kept && ($next->name === 'input' || self::isRaw($next) || self::isRawSpan($next));
                if ($raw && !self::keepsRaw($next, $context)) {
                    continue;
                }
                foreach (array_reverse($next->children) as $child) {
                    $pending[] = [$child, $kept || $raw];
                }
            }
        }

        return $value;
    }

    /**
     * C2-M-057: an element of the treatment `drop` is reported unless its row says otherwise.
     */
    public static function drop(HtmlNode $node, ImportContext $context): void
    {
        if ($node->name !== 'rp') {
            $context->report($node, 'import-element-dropped', 'HTML ' . $node->name . ' dropped');
        }
    }

    /**
     * C2-M-065, C2-M-067: the outer HTML of a comment or element as the HTML Standard serializes it, without the
     * reserved names.
     */
    public static function outer(HtmlNode $node): string
    {
        if ($node->isComment()) {
            return '<!--' . $node->name . '-->';
        }
        if ($node->isText()) {
            $parent = $node->parent;
            if ($parent !== null && !$parent->foreign && isset(self::RAW_TEXT[$parent->name])) {
                return $node->name;
            }

            return str_replace(['&', "\u{00A0}", '<', '>'], ['&amp;', '&nbsp;', '&lt;', '&gt;'], $node->name);
        }
        if (!$node->isElement()) {
            return '';
        }
        $out = '<' . $node->name;
        foreach ($node->attrs as $name => $value) {
            if (!Attrs::isCarrier((string)$name)) {
                $out .= ' ' . $name . '="' . str_replace(['&', "\u{00A0}", '"'], ['&amp;', '&nbsp;', '&quot;'], $value) . '"';
            }
        }
        $out .= '>';
        if (!$node->foreign && isset(VoidElements::ALL[$node->name])) {
            return $out;
        }
        foreach ($node->content ?? $node->children as $child) {
            $out .= self::outer($child);
        }

        return $out . '</' . $node->name . '>';
    }
}

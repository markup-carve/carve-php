<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * Internal: the tree edits the navigation extensions share (the carve-js `navigation/common.ts`).
 *
 * @internal
 */
final class NavTree
{
    /**
     * @var array<string, true>
     */
    private const NOT_CHILDREN = [
        'pos' => true,
        'segments' => true,
        'attrs' => true,
        'data' => true,
        'metadata' => true,
        'source' => true,
        'payload' => true,
        'props' => true,
    ];

    /**
     * Visits every node below `$root` in document order, slots included, and splices in what `$rewrite` returns: null
     * keeps the node and visits its children, a list replaces it. Fallbacks are visited only with `$fallbacks`.
     *
     * @param \MarkupCarve\Carve\Node $root
     * @param \Closure(\MarkupCarve\Carve\Node, array<\MarkupCarve\Carve\Node>): (array<\MarkupCarve\Carve\Node>|null) $rewrite
     * @param bool $fallbacks
     * @param array<\MarkupCarve\Carve\Node> $ancestors
     * @param bool $visitReplacements
     *
     * @return void
     */
    public static function rewrite(
        Node $root,
        Closure $rewrite,
        bool $fallbacks,
        array $ancestors = [],
        bool $visitReplacements = true,
    ): void {
        $ancestors[] = $root;
        if ($root->children !== null) {
            $children = self::rewriteList($root->children, $rewrite, $fallbacks, $ancestors, $visitReplacements);
            if ($children !== null) {
                $root->children = $children;
            }
        }
        foreach ($root->f as $key => $value) {
            if (isset(self::NOT_CHILDREN[$key]) || ($key === 'fallback' && !$fallbacks)) {
                continue;
            }
            if ($value instanceof Node) {
                self::rewrite($value, $rewrite, $fallbacks, $ancestors, $visitReplacements);
            } elseif (is_array($value) && self::isList($value)) {
                $list = self::rewriteList($value, $rewrite, $fallbacks, $ancestors, $visitReplacements);
                if ($list !== null) {
                    $root->f[$key] = $list;
                }
            } elseif (is_array($value)) {
                $changed = false;
                foreach ($value as $slot => $list) {
                    if (is_array($list) && self::isList($list)) {
                        $list = self::rewriteList($list, $rewrite, $fallbacks, $ancestors, $visitReplacements);
                        if ($list !== null) {
                            $value[$slot] = $list;
                            $changed = true;
                        }
                    }
                }
                if ($changed) {
                    $root->f[$key] = $value;
                }
            }
        }
    }

    /**
     * The list with the replacements spliced in, or null where `$rewrite` replaced nothing and the list is a list.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param \Closure(\MarkupCarve\Carve\Node, array<\MarkupCarve\Carve\Node>): (array<\MarkupCarve\Carve\Node>|null) $rewrite
     * @param bool $fallbacks
     * @param array<\MarkupCarve\Carve\Node> $ancestors
     * @param bool $visitReplacements
     *
     * @return array<\MarkupCarve\Carve\Node>|null
     */
    private static function rewriteList(array $list, Closure $rewrite, bool $fallbacks, array $ancestors, bool $visitReplacements): ?array
    {
        $out = null;
        $at = 0;
        foreach ($list as $item) {
            $replaced = $rewrite($item, $ancestors);
            if ($replaced === null) {
                self::rewrite($item, $rewrite, $fallbacks, $ancestors, $visitReplacements);
                if ($out !== null) {
                    $out[] = $item;
                }
                $at++;

                continue;
            }
            $out ??= array_values(array_slice($list, 0, $at));
            foreach ($replaced as $node) {
                if ($visitReplacements) {
                    self::rewrite($node, $rewrite, $fallbacks, $ancestors, true);
                }
                $out[] = $node;
            }
            $at++;
        }

        return $out ?? (array_is_list($list) ? null : array_values($list));
    }

    /**
     * @phpstan-assert-if-true array<\MarkupCarve\Carve\Node> $value
     *
     * @param array<mixed> $value
     */
    private static function isList(array $value): bool
    {
        if ($value === [] || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!$item instanceof Node) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Node $root
     * @param \Closure(\MarkupCarve\Carve\Node, array<\MarkupCarve\Carve\Node>): void $visit
     * @param bool $fallbacks
     *
     * @return void
     */
    public static function visit(Node $root, Closure $visit, bool $fallbacks): void
    {
        self::rewrite($root, static function (Node $node, array $ancestors) use ($visit): ?array {
            $visit($node, $ancestors);

            return null;
        }, $fallbacks);
    }

    /**
     * C2-X-054: a node the transform inserts or marks is declared on the view.
     *
     * @param \MarkupCarve\Carve\Node $view
     * @param string $name
     * @param array<string> $slots
     *
     * @return void
     */
    public static function declare(Node $view, string $name, array $slots = []): void
    {
        $declared = is_array($view->f['extensions'] ?? null) ? $view->f['extensions'] : [];
        foreach ($declared as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === $name) {
                return;
            }
        }
        $declared[] = ['name' => $name, 'version' => '1', 'required' => false, 'slots' => $slots];
        $view->f['extensions'] = $declared;
    }

    public static function attrs(Node $node): ?Attrs
    {
        $attrs = $node->attrs();

        return $attrs instanceof Attrs ? $attrs : null;
    }

    public static function headingId(Node $heading): ?string
    {
        $generated = $heading->f['generatedId'] ?? null;

        return self::attrs($heading)->id ?? (is_string($generated) ? $generated : null);
    }

    private static function isChrome(Node $node): bool
    {
        $data = $node->f['data'] ?? null;

        return is_array($data) && in_array('chrome', $data, true);
    }

    public static function text(string $value): Node
    {
        $node = new Node('text');
        $node->f['value'] = $value;

        return $node;
    }

    /**
     * The display text a transform derives from a heading: a copy of its inlines without inserted chrome, notes and ids.
     *
     * @param array<\MarkupCarve\Carve\Node> $children
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function derivedInlines(array $children): array
    {
        $copy = array_map(Extensions::copy(...), array_values(array_filter($children, static fn (Node $n): bool => !self::isChrome($n))));
        $holder = new Node('span', $copy);
        self::rewrite($holder, static function (Node $node): ?array {
            if (self::isChrome($node) || $node->type === 'footnote_ref' || $node->type === 'inline_footnote') {
                return [];
            }
            $attrs = self::attrs($node);
            if ($attrs !== null && $attrs->id !== null) {
                $rest = clone $attrs;
                $rest->id = null;
                $rest->idRange = null;
                if ($rest->isEmpty()) {
                    unset($node->f['attrs']);
                } else {
                    $node->f['attrs'] = $rest;
                }
            }

            return null;
        }, true);
        $copy = $holder->children ?? [];
        $first = $copy[0] ?? null;
        if ($first !== null && $first->type === 'text') {
            $first->f['value'] = ltrim(PlainText::str($first->f['value'] ?? ''));
        }
        $last = $copy[count($copy) - 1] ?? null;
        if ($last !== null && $last->type === 'text') {
            $last->f['value'] = rtrim(PlainText::str($last->f['value'] ?? ''));
        }

        return array_values(array_filter($copy, static fn (Node $n): bool => $n->type !== 'text' || ($n->f['value'] ?? '') !== ''));
    }

    /**
     * Indents each line of `$html` by `$depth` levels of two spaces, except the content of a `<pre>`.
     */
    public static function indent(string $html, int $depth): string
    {
        $pad = str_repeat('  ', $depth);
        $pre = false;
        $out = [];
        foreach (explode("\n", $html) as $line) {
            $out[] = $pre || $line === '' ? $line : $pad . $line;
            if (preg_match('/<pre[\s>]/u', $line) === 1) {
                $pre = true;
            }
            if (str_contains($line, '</pre>')) {
                $pre = false;
            }
        }

        return implode("\n", $out);
    }

    /**
     * @param string $href
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function link(string $href, array $children, ?Attrs $attrs = null): Node
    {
        $link = new Node('link', $children);
        $link->f['href'] = $href;
        if ($attrs !== null) {
            $link->f['attrs'] = $attrs;
        }

        return $link;
    }
}

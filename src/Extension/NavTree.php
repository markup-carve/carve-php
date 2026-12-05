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
     * @var string
     */
    private const HEADING_REFERENCE = 'heading-reference';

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
        $attrs = $node->f['attrs'] ?? null;

        return $attrs instanceof Attrs ? $attrs : null;
    }

    public static function headingId(Node $heading): ?string
    {
        $generated = $heading->f['generatedId'] ?? null;

        return self::attrs($heading)->id ?? (is_string($generated) ? $generated : null);
    }

    /**
     * C2-X-055 allocates generated ids again over the final view, from the edited text; a transform that edits the
     * text of a heading keeps its id by writing it as the heading's id.
     */
    public static function pinId(Node $heading): void
    {
        $generated = $heading->f['generatedId'] ?? null;
        if (self::attrs($heading)?->id !== null || !is_string($generated)) {
            return;
        }
        $attrs = self::attrs($heading);
        $attrs = $attrs === null ? new Attrs() : clone $attrs;
        $attrs->id = $generated;
        $heading->f['attrs'] = $attrs;
    }

    /**
     * Marks render chrome a transform inserted, such as a section number, under the name of its extension.
     */
    public static function chrome(Node $node, string $owner): Node
    {
        $node->f['data'] = [$owner => 'chrome'];

        return $node;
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
     * Sets a pair of the attributes, replacing an authored key of any case (HTML attribute names fold case).
     */
    public static function setPair(Node $node, string $name, string $value): void
    {
        $attrs = self::attrs($node);
        $attrs = $attrs === null ? new Attrs() : clone $attrs;
        $attrs->pairs = array_values(array_filter($attrs->pairs, static fn (array $p): bool => strtolower($p[0]) !== $name));
        $attrs->pairs[] = [$name, $value];
        $node->f['attrs'] = $attrs;
    }

    public static function pairOf(Node $node, string $name): ?string
    {
        foreach (self::attrs($node)->pairs ?? [] as [$key, $value]) {
            if (strtolower($key) === $name) {
                return $value;
            }
        }

        return null;
    }

    public static function removePair(Node $node, string $name): void
    {
        $attrs = self::attrs($node);
        if ($attrs === null) {
            return;
        }
        $kept = array_values(array_filter($attrs->pairs, static fn (array $p): bool => strtolower($p[0]) !== $name));
        if (count($kept) === count($attrs->pairs)) {
            return;
        }
        $copy = clone $attrs;
        $copy->pairs = $kept;
        if ($copy->id === null && $copy->classes === [] && $copy->pairs === []) {
            unset($node->f['attrs']);
        } else {
            $node->f['attrs'] = $copy;
        }
    }

    /**
     * The links that are references a heading resolved (C2-H-083), before or after `freezeReferences()`.
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function headingReferences(Node $view): array
    {
        $definitions = [];
        $included = [];
        $links = [];
        self::visit($view, static function (Node $node, array $ancestors) use (&$definitions, &$included, &$links): void {
            if ($node->type === 'link_reference_definition') {
                $parent = $ancestors[count($ancestors) - 1];
                $key = PlainText::str($node->f['key'] ?? '');
                if ($parent->type === 'include') {
                    $included[PlainText::str($parent->f['file'] ?? '')][$key] = true;
                } else {
                    $definitions[$key] = true;
                }
            }
            $href = $node->f['href'] ?? null;
            $data = $node->f['data'] ?? null;
            if (
                $node->type === 'link' && is_string($href) && str_starts_with($href, '#')
                && (isset($node->f['key']) || is_array($data) && self::hasFrozenReference($data))
            ) {
                $links[] = $node;
            }
        }, true);

        return array_values(array_filter(
            $links,
            static fn (Node $link): bool => !isset($link->f['key']) || !self::isDefined($link, $definitions, $included),
        ));
    }

    /**
     * @param array<mixed> $data
     */
    private static function hasFrozenReference(array $data): bool
    {
        foreach ($data as $value) {
            if (is_string($value) && str_starts_with($value, self::HEADING_REFERENCE . "\0")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a link definition decides the reference: one of its own file, else of a file further out (C2-N-054).
     *
     * @param \MarkupCarve\Carve\Node $link
     * @param array<true> $definitions The keys of the document.
     * @param array<array<true>> $included The keys of each included file.
     *
     * @return bool
     */
    private static function isDefined(Node $link, array $definitions, array $included): bool
    {
        $key = PlainText::str($link->f['key']);
        foreach ($link->includeChain as $file) {
            if (isset($included[$file][$key])) {
                return true;
            }
        }

        return isset($definitions[$key]);
    }

    /**
     * The render resolves a reference against the heading text again, so a transform that edits that text first turns
     * each reference a heading resolved into a direct link to the same id.
     */
    public static function freezeReferences(Node $view, string $owner): void
    {
        foreach (self::headingReferences($view) as $link) {
            if (!isset($link->f['key'])) {
                continue;
            }
            $key = PlainText::str($link->f['key']);
            $form = $link->f['refForm'] ?? null;
            unset($link->f['key'], $link->f['namespace'], $link->f['refForm']);
            $data = is_array($link->f['data'] ?? null) ? $link->f['data'] : [];
            $data[$owner] = self::HEADING_REFERENCE . "\0" . match ($form) {
                'collapsed' => 'c', 'shortcut' => 's', default => 'f',
            } . $key;
            $link->f['data'] = $data;
        }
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
     * The display text of each heading id, read before a transform edits the headings.
     *
     * @param \MarkupCarve\Carve\Node $view
     * @param array<string, int> $sources Set to the object id of the heading each text was read from.
     *
     * @return array<string, array<\MarkupCarve\Carve\Node>>
     */
    public static function headingTexts(Node $view, array &$sources = []): array
    {
        $texts = [];
        self::visit($view, static function (Node $node) use (&$texts, &$sources): void {
            if ($node->type !== 'heading') {
                return;
            }
            $id = self::headingId($node);
            if ($id !== null && !isset($texts[$id])) {
                $texts[$id] = self::derivedInlines($node->children ?? []);
                $sources[$id] = spl_object_id($node);
            }
        }, false);

        return $texts;
    }

    /**
     * A cross-reference writes the text of its heading (C2-I-096), which the render reads from the edited heading;
     * each one to a heading in `$texts` becomes a direct link with the text from before the edit. `$numbered` may
     * replace a cross-reference first, given its key.
     *
     * @param \MarkupCarve\Carve\Node $view
     * @param array<string, array<\MarkupCarve\Carve\Node>> $texts
     * @param string $owner
     * @param (\Closure(\MarkupCarve\Carve\Node, string): (array<\MarkupCarve\Carve\Node>|null))|null $numbered
     * @param (\Closure(string, array<\MarkupCarve\Carve\Node>): array<\MarkupCarve\Carve\Node>)|null $titles `titleCopies()`.
     *
     * @return void
     */
    public static function freezeCrossReferences(
        Node $view,
        array $texts,
        string $owner,
        ?Closure $numbered = null,
        ?Closure $titles = null,
    ): void {
        $titles ??= self::titleCopies($texts, $owner);
        self::rewrite($view, static function (Node $node) use ($texts, $owner, $numbered, $titles): ?array {
            if (!self::isTitleXref($node)) {
                return null;
            }
            $key = PlainText::str($node->f['key'] ?? '');
            $replaced = $numbered === null ? null : $numbered($node, $key);
            if ($replaced !== null || !isset($texts[$key])) {
                return $replaced;
            }

            return [self::crossReferenceLink($node, $key, $titles('t:' . $key, $texts[$key]), $owner)];
        }, true, visitReplacements: false);
    }

    /**
     * `copiedTitle()` with a cache: the first call for a cache key copies the title, each later one copies that copy.
     *
     * @param array<string, array<\MarkupCarve\Carve\Node>> $texts
     * @param string $owner
     *
     * @return \Closure(string, array<\MarkupCarve\Carve\Node>): array<\MarkupCarve\Carve\Node>
     */
    public static function titleCopies(array $texts, string $owner): Closure
    {
        $made = [];

        return static function (string $cacheKey, array $title) use (&$made, $texts, $owner): array {
            if (!isset($made[$cacheKey])) {
                return $made[$cacheKey] = self::copiedTitle($title, $texts, $owner);
            }

            $copies = [];
            foreach ($made[$cacheKey] as $template) {
                $copy = Extensions::copy($template);
                CopyLedger::record($copy, $template);
                $copies[] = $copy;
            }

            return $copies;
        };
    }

    /**
     * carve#6540: a copy of a heading title, in which a cross-reference stays a link to its target with the target's
     * plain title. It copies no title again, so the copies stay linear in the input and a title that cites itself ends.
     *
     * @param array<\MarkupCarve\Carve\Node> $title
     * @param array<string, array<\MarkupCarve\Carve\Node>> $texts
     * @param string $owner
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function copiedTitle(array $title, array $texts, string $owner): array
    {
        $holder = new Node('span', array_map(Extensions::copy(...), $title));
        self::rewrite($holder, static function (Node $node) use ($texts, $owner): ?array {
            if (!self::isTitleXref($node)) {
                return null;
            }
            $key = PlainText::str($node->f['key'] ?? '');
            if (!isset($texts[$key])) {
                return null;
            }

            return [self::crossReferenceLink($node, $key, [self::text(PlainText::of($texts[$key]))], $owner)];
        }, true, visitReplacements: false);

        return $holder->children ?? [];
    }

    /**
     * @param \MarkupCarve\Carve\Node $xref
     * @param string $key
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param string $owner
     */
    public static function crossReferenceLink(Node $xref, string $key, array $children, string $owner): Node
    {
        $link = self::link('#' . $key, $children, self::attrs($xref));
        $data = is_array($xref->f['data'] ?? null) ? $xref->f['data'] : [];
        $data[$owner] = 'heading-xref' . "\0" . $key;
        $link->f['data'] = $data;

        return $link;
    }

    /**
     * A heading cross-reference that writes the title of its target (no other display mode).
     */
    public static function isTitleXref(Node $node): bool
    {
        $display = $node->f['display'] ?? null;

        return $node->type === 'xref' && ($node->f['namespace'] ?? null) === 'heading' && ($display === null || $display === 'title');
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

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HtmlNode;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use Throwable;

/**
 * The balanced 0.1 Markdown roundtrip comments that carry a definition list through GFM's HTML bridge (carve#7260).
 *
 * @internal
 */
final class GfmDefinitionCarriers
{
    /**
     * CARVE-P11-063: depth 2 and deeper follows `carve:` directly; only definition-list markers carry one.
     *
     * @var string
     */
    private const MARKER = '/^[ \t]*<!-- carve:([2-9]|[1-9]\d+)?(?: (::[ \t][^\r\n]*?|:))? -->[ \t]*$/';

    /**
     * @var string
     */
    private const PRELUDE = '/^[ \t]*<!-- carve: (\{[^{}\r\n]*\}) -->[ \t]*$/';

    /**
     * @var string
     */
    private const SLOT = 'data-carve-gfm-list';

    /**
     * Restores 0.1 roundtrip definition lists at each HTML host before the admonition carriers pair.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $root
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format
     * @param string $input
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Value\Attributes> The carried attributes per list slot.
     */
    public static function prepare(HtmlNode $root, RawPlaceholders $raw, ImportFormat $format, string $input): array
    {
        if ($format !== ImportFormat::Gfm || !str_contains($input, '<!-- carve:')) {
            return [];
        }
        $token = 'CARVELIST';
        while (str_contains($input, $token)) {
            $token .= 'X';
        }
        $attrs = [];
        $pending = [$root];
        while ($pending !== []) {
            $host = array_pop($pending);
            self::pairSiblings($host, $raw, $token, $attrs);
            foreach ($host->children as $child) {
                if ($child->isElement()) {
                    $pending[] = $child;
                }
            }
        }

        return $attrs;
    }

    /**
     * Puts each carried attribute block back on its list once the HTML bridge has mapped the tree.
     *
     * @param array<mixed> $nodes
     * @param array<string, \MarkupCarve\Carve\Ast\Value\Attributes> $attrs
     */
    public static function restoreAttrs(array &$nodes, array $attrs): void
    {
        if ($attrs === []) {
            return;
        }
        $input = new ReadonlyInput(positions: false);
        self::restoreEach($nodes, $attrs, $input);
    }

    /**
     * @param array<mixed> $nodes
     * @param array<string, \MarkupCarve\Carve\Ast\Value\Attributes> $attrs
     * @param \MarkupCarve\Carve\Writer\ReadonlyInput $input
     */
    private static function restoreEach(array &$nodes, array $attrs, ReadonlyInput $input): void
    {
        foreach ($nodes as &$node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'definition_list') {
                $saved = self::slotOf($node);
                if ($saved !== null && isset($attrs[$saved])) {
                    $node['attrs'] = $input->value($attrs[$saved]);
                }
            }
            if (is_array($node['children'] ?? null)) {
                self::restoreEach($node['children'], $attrs, $input);
            }
        }
        unset($node);
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function slotOf(array $node): ?string
    {
        $attrs = $node['attrs'] ?? null;
        $entries = is_array($attrs) ? ($attrs['keyValues'] ?? null) : null;
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_array($entry) && ($entry[0] ?? null) === self::SLOT && is_string($entry[1] ?? null)) {
                return $entry[1];
            }
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     */
    private static function rawComment(HtmlNode $node, RawPlaceholders $raw): ?string
    {
        $kept = $node->isComment() ? $raw->fromCommentData($node->name) : null;

        return $kept !== null && $kept['format'] === 'html' ? $kept['value'] : null;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     *
     * @return array{depth: int, kind: string}|null
     */
    private static function marker(HtmlNode $node, RawPlaceholders $raw): ?array
    {
        $value = self::rawComment($node, $raw);
        if ($value === null || preg_match(self::MARKER, $value, $m) !== 1) {
            return null;
        }
        $depth = ($m[1] ?? '') === '' ? 1 : (int)$m[1];
        $payload = $m[2] ?? null;
        $kind = $payload === null ? 'closer' : ($payload === ':' ? 'description' : 'term');

        return ['depth' => $depth, 'kind' => $kind];
    }

    private static function blank(HtmlNode $node): bool
    {
        return $node->isText() && preg_match('/^[ \t\r\n]*$/', $node->name) === 1;
    }

    /**
     * The all-bold paragraph 0.1 writes for a term: its single `strong` holds the term content.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param int $from
     *
     * @return array{at: int, strong: \MarkupCarve\Carve\Import\HtmlNode}|null
     */
    private static function fallbackTerm(array $nodes, int $from): ?array
    {
        $at = $from;
        $count = count($nodes);
        while ($at < $count && self::blank($nodes[$at])) {
            $at++;
        }
        $paragraph = $nodes[$at] ?? null;
        if ($paragraph === null || !$paragraph->isElement('p')) {
            return null;
        }
        $inner = array_values(array_filter($paragraph->children, static fn (HtmlNode $child): bool => !self::blank($child)));

        return count($inner) === 1 && $inner[0]->isElement('strong') ? ['at' => $at, 'strong' => $inner[0]] : null;
    }

    /**
     * A term continues the list at its depth or opens one inside the description one level up.
     *
     * @param array<bool> $lists
     * @param int $depth
     */
    private static function openTerm(array &$lists, int $depth): bool
    {
        $open = count($lists);
        if ($depth === $open) {
            $lists[$depth - 1] = false;

            return true;
        }
        if ($depth === $open + 1 && ($depth === 1 || $lists[$open - 1] === true)) {
            $lists[] = false;

            return true;
        }

        return false;
    }

    /**
     * A description or closer belongs to the innermost open list.
     *
     * @param array<bool> $lists
     * @param array{depth: int, kind: string} $seen
     */
    private static function describeOrClose(array &$lists, array $seen): bool
    {
        if ($seen['depth'] !== count($lists)) {
            return false;
        }
        if ($seen['kind'] === 'description') {
            $lists[$seen['depth'] - 1] = true;
        } else {
            array_pop($lists);
        }

        return true;
    }

    /**
     * carrierDepthsPair in 0.1.17: a nested list opens only inside a description of the list one level up. A block
     * between a term's fallback and the next marker has no slot in the list, so the set is not one 0.1 wrote.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     */
    private static function balanced(array $nodes, RawPlaceholders $raw): bool
    {
        $lists = [];
        $found = false;
        $afterTerm = false;
        $count = count($nodes);
        for ($at = 0; $at < $count; $at++) {
            $node = $nodes[$at];
            $seen = self::marker($node, $raw);
            if ($seen === null) {
                if ($afterTerm && !self::blank($node)) {
                    return false;
                }

                continue;
            }
            $found = true;
            $afterTerm = $seen['kind'] === 'term';
            if ($seen['kind'] === 'term') {
                $fallback = self::fallbackTerm($nodes, $at + 1);
                if ($fallback === null || !self::openTerm($lists, $seen['depth'])) {
                    return false;
                }
                $at = $fallback['at'];
            } elseif (!self::describeOrClose($lists, $seen)) {
                return false;
            }
        }

        return $found && $lists === [];
    }

    private static function term(HtmlNode $list, HtmlNode $strong): void
    {
        $dt = new HtmlNode(HtmlNode::ELEMENT, 'dt');
        foreach ($strong->children as $child) {
            $dt->append($child);
        }
        $strong->children = [];
        $list->append($dt);
    }

    /**
     * Attribute carrier lines immediately before a list's first term travel with that list, as 0.1 read them.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $siblings
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param \MarkupCarve\Carve\Import\HtmlNode $list
     * @param string $token
     * @param array<string, \MarkupCarve\Carve\Ast\Value\Attributes> $attrs
     */
    private static function takePreludes(array &$siblings, RawPlaceholders $raw, HtmlNode $list, string $token, array &$attrs): void
    {
        $preludes = [];
        $at = count($siblings) - 1;
        while ($at >= 0) {
            $node = $siblings[$at];
            if (self::blank($node)) {
                $at--;

                continue;
            }
            $value = self::rawComment($node, $raw);
            if ($value === null || preg_match(self::PRELUDE, $value, $m) !== 1) {
                break;
            }
            array_unshift($preludes, preg_replace('/--(\\\\*)\\\\>/', '--$1>', $m[1]) ?? $m[1]);
            $at--;
        }
        $kept = $preludes === [] ? null : self::preludeAttrs($preludes);
        if ($kept === null) {
            return;
        }
        foreach (array_splice($siblings, $at + 1) as $node) {
            $node->parent = null;
        }
        $key = $token . count($attrs);
        $attrs[$key] = $kept;
        $list->attrs[self::SLOT] = $key;
    }

    /**
     * @param array<string> $preludes
     */
    private static function preludeAttrs(array $preludes): ?Attributes
    {
        try {
            $blocks = Carve::parse(implode("\n", $preludes) . "\n:: t\n: d\n", positions: false)->children;
        } catch (Throwable) {
            return null;
        }
        $parsed = $blocks[0] ?? null;

        return $parsed instanceof DefinitionList ? $parsed->attrs : null;
    }

    /**
     * Rebuilds one host's definition lists from balanced 0.1 roundtrip markers; an unbalanced set stays comments.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param string $token
     * @param array<string, \MarkupCarve\Carve\Ast\Value\Attributes> $attrs
     */
    private static function pairSiblings(HtmlNode $host, RawPlaceholders $raw, string $token, array &$attrs): void
    {
        $nodes = $host->children;
        if (!self::balanced($nodes, $raw)) {
            return;
        }
        $result = [];
        /** @var array<\MarkupCarve\Carve\Import\Hub\GfmDefinitionFrame> $open */
        $open = [];
        $count = count($nodes);
        for ($at = 0; $at < $count; $at++) {
            $node = $nodes[$at];
            $seen = self::marker($node, $raw);
            $top = end($open);
            if ($seen === null) {
                if ($top === false) {
                    $node->parent = $host;
                    $result[] = $node;
                } else {
                    $top->description?->append($node);
                }
            } elseif ($seen['kind'] === 'closer') {
                array_pop($open);
            } elseif ($top !== false && $seen['kind'] === 'description') {
                $top->description = new HtmlNode(HtmlNode::ELEMENT, 'dd');
                $top->list->append($top->description);
            } else {
                $at = self::placeTerm($open, $seen['depth'], $nodes, $at, $raw, $result, $host, $token, $attrs);
            }
        }
        $host->children = $result;
    }

    /**
     * A term marker: opens a list when it goes one level deeper, then moves the bold fallback's content into a `dt`.
     *
     * @param array<\MarkupCarve\Carve\Import\Hub\GfmDefinitionFrame> $open
     * @param int $depth
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param int $at
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $result
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     * @param string $token
     * @param array<string, \MarkupCarve\Carve\Ast\Value\Attributes> $attrs
     *
     * @return int The index of the fallback paragraph the term consumed.
     */
    private static function placeTerm(
        array &$open,
        int $depth,
        array $nodes,
        int $at,
        RawPlaceholders $raw,
        array &$result,
        HtmlNode $host,
        string $token,
        array &$attrs,
    ): int {
        $top = end($open);
        if ($depth > count($open)) {
            $list = new HtmlNode(HtmlNode::ELEMENT, 'dl');
            if ($top === false) {
                self::takePreludes($result, $raw, $list, $token, $attrs);
                $list->parent = $host;
                $result[] = $list;
            } elseif ($top->description !== null) {
                self::takePreludes($top->description->children, $raw, $list, $token, $attrs);
                $top->description->append($list);
            }
            $top = new GfmDefinitionFrame($list);
            $open[] = $top;
        }
        if ($top === false) {
            return $at;
        }
        $top->description = null;
        $fallback = self::fallbackTerm($nodes, $at + 1);
        if ($fallback === null) {
            return $at;
        }
        self::term($top->list, $fallback['strong']);

        return $fallback['at'];
    }
}

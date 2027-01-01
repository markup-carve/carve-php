<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The nodes that whitespace normalization reads, each with its HTML owner. Inline nodes carry no owner outside a line
 * block, so a removal is replayed here to find the node it is reported at.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class WhitespaceReplay
{
    /**
     * @var array<string>
     */
    private const KEPT_EMPTY = ['img', 'kbd', 'time'];

    /**
     * @var array<string>
     */
    private const MARKS = ['b', 'code', 'em', 'i', 'strong'];

    private ?HtmlNode $changed = null;

    private function __construct(private readonly bool $rawHtml)
    {
    }

    /**
     * The owner of the first whitespace that C2-M-017 removes around a line ending.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<int, true> $dropped Positions that give no content.
     * @param bool $rawHtml
     */
    public static function changedSource(array $nodes, array $dropped, bool $rawHtml): ?HtmlNode
    {
        $nodes = $dropped === [] ? $nodes : array_diff_key($nodes, $dropped);
        $replay = new self($rawHtml);
        $plain = $replay->changedText($nodes);
        if ($plain !== null) {
            return $plain;
        }
        $replay->normalized($nodes);

        return $replay->changed;
    }

    /**
     * The first text with a line ending, when whitespace stands beside that ending in the text itself and only marks
     * and links precede it; null leaves the answer to the replay.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private function changedText(array $nodes): ?HtmlNode
    {
        foreach ($nodes as $node) {
            if ($node->isText()) {
                $end = strcspn($node->name, "\r\n");
                if ($end === strlen($node->name)) {
                    continue;
                }

                return $node->sourceStart >= 0 && preg_match('/\A[^\r\n]*[^ \t\r\n](?:[ \t]+[\r\n]|\r?\n[ \t])/', $node->name) === 1
                    ? $node
                    : null;
            }
            if ($node->foreign || (!in_array($node->name, self::MARKS, true) && !($node->name === 'a' && $node->has('href')))) {
                return null;
            }
        }

        return null;
    }

    /**
     * The owner of the first or last inline node of a block.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param bool $last
     * @param bool $rawHtml
     */
    public static function edgeSource(array $nodes, bool $last, bool $rawHtml): ?HtmlNode
    {
        $outer = $last ? end($nodes) : reset($nodes);
        if ($outer !== false && $outer->isText() && $outer->sourceStart >= 0 && !$outer->isBlank()) {
            return $outer;
        }
        $replay = new self($rawHtml);
        if ($outer !== false && $outer->isBlank() && $outer->name !== '' && $replay->keepsEdge($nodes, $last)) {
            return $outer->sourceStart >= 0 ? $outer : null;
        }
        $items = $replay->normalized($nodes);
        $edge = $items[$last ? count($items) - 1 : 0] ?? null;
        // A break that the parser adds has no place in the input, so its report gets none.
        $owner = $edge === null ? null : $replay->owner($edge, !$last) ?? $edge[Breaks::SOURCE] ?? null;
        if ($owner instanceof HtmlNode) {
            return $owner;
        }
        $texts = array_values(array_filter($nodes, static fn (HtmlNode $node): bool => $node->isText()));
        $text = $texts[$last ? count($texts) - 1 : 0] ?? null;

        return $text === null || $text->sourceStart < 0 ? null : $text;
    }

    /**
     * Whether the blank text at the edge of `$nodes` gives the outermost inline node, as it does beside a node that is
     * neither whitespace nor a break.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param bool $last
     */
    private function keepsEdge(array $nodes, bool $last): bool
    {
        if ($last) {
            end($nodes);
            $beside = prev($nodes);
        } else {
            reset($nodes);
            $beside = next($nodes);
        }
        if ($beside === false) {
            return true;
        }
        if (!$beside->isText()) {
            return $this->items($beside) === [['type' => 'opaque']];
        }
        // The text before the edge keeps its last line where that line has content.
        $kept = rtrim($beside->name, Whitespace::HORIZONTAL);

        return $last && $kept !== '' && !str_contains("\r\n", $kept[-1]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     *
     * @return array<array<string, DecodedValue>>
     */
    private function normalized(array $nodes): array
    {
        $items = [];
        foreach ($nodes as $node) {
            array_push($items, ...$this->items($node));
        }
        $out = [];
        $changed = null;
        foreach (Whitespace::coalesce($items) as $item) {
            $before = $out[count($out) - 1] ?? null;
            if (Whitespace::appendNormalized($out, $item)) {
                $changed ??= $this->changedOwner($item, $before);
            }
        }
        // Each unwrapped element is normalized and reported on its own, so the outer change comes last.
        $this->changed = $changed;

        return $out;
    }

    /**
     * @return array<array<string, DecodedValue>>
     */
    private function items(HtmlNode $node): array
    {
        if ($node->isText()) {
            return Whitespace::soft($node->name, $node);
        }
        if ($node->deniedImage) {
            return Whitespace::soft((string)$node->attr('alt'), $node);
        }
        if ($node->isElement('br')) {
            return [['type' => 'hard_break', Breaks::SOURCE => $node]];
        }
        if (Elements::isRaw($node) || Elements::isRawSpan($node) || $node->isElement('input')) {
            return $this->rawHtml ? [['type' => 'opaque']] : [];
        }
        if ($node->isElement() && Elements::treatment($node) === 'drop') {
            return [];
        }
        if ($node->isElement() && (Elements::treatment($node) === 'unwrap' || Elements::isOrphan($node) || $this->isBareAnchor($node))) {
            return $this->normalized($node->children);
        }
        if ($node->isElement('math') && InlineReader::texSource($node) === null) {
            return $this->textItems($node);
        }

        return $this->isDroppedEmpty($node) ? [] : [['type' => 'opaque']];
    }

    /**
     * @return array<array<string, DecodedValue>>
     */
    private function textItems(HtmlNode $node): array
    {
        $items = [];
        foreach ($node->children as $child) {
            array_push($items, ...($child->isText() ? Whitespace::soft($child->name, $child) : $this->textItems($child)));
        }

        return $items;
    }

    /**
     * C2-M-051: an anchor that gives neither a link nor a span leaves its content.
     */
    private function isBareAnchor(HtmlNode $node): bool
    {
        return $node->isElement('a') && array_diff_key($node->attrs, ['data-carve-snippet' => true]) === []
            && (new SnippetCarrier($node->attr('data-carve-snippet') ?? ''))->mode !== 'inline';
    }

    /**
     * C2-M-069: an element that needs content and has none is dropped.
     */
    private function isDroppedEmpty(HtmlNode $node): bool
    {
        return $node->isElement() && $node->children === [] && $node->attrs === [] && !in_array($node->name, self::KEPT_EMPTY, true);
    }

    /**
     * @param array<string, DecodedValue> $item
     * @param array<string, DecodedValue>|null $before
     */
    private function changedOwner(array $item, ?array $before): ?HtmlNode
    {
        $type = $before['type'] ?? null;
        if ($before !== null && $item['type'] === 'soft_break' && $type === 'text') {
            $value = J::str($before, 'value');
            if (rtrim($value, Whitespace::HORIZONTAL) !== $value) {
                return $this->owner($before, false);
            }
        }
        if ($before !== null && $item['type'] === 'hard_break' && $type === 'soft_break') {
            return $this->owner($before, false);
        }

        return $this->owner($item, $item['type'] === 'text');
    }

    /**
     * @param array<string, DecodedValue> $item
     * @param bool $first
     */
    private function owner(array $item, bool $first): ?HtmlNode
    {
        $break = $item[Breaks::SOURCE] ?? null;
        $source = $item['_htmlSource'] ?? null;
        $owner = $source instanceof InlineSource ? ($first ? $source->first : $source->last) : $break;

        return $owner instanceof HtmlNode && $owner->sourceStart >= 0 ? $owner : null;
    }
}

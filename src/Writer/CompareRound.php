<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;

/**
 * Compare inline lists in source order. A read-back construct may hide later nodes; stepping
 * over its spelling lets the same repair round report escapes behind the first mismatch.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class CompareRound
{
    use CompareRoundMatches;

    /**
     * The marks of braced openers (C2-I-055), as carve-js `BRACED_MARKS`.
     *
     * @var string
     */
    private const BRACED_MARKS = '*+,-/=^_~';

    /**
     * @var array<string, array<int, true>>
     */
    private array $asks = [];

    /**
     * @var array<string, int> The written start offset of each expected text, by path.
     */
    private array $starts = [];

    /**
     * @var array<string, int> The written start offset of each expected inline node, by `RepairTrace::packPath()`.
     */
    private array $nodeStarts = [];

    /**
     * @var array<array{string, int}> Inline sibling lists the comparison stopped before finishing.
     */
    private array $stops = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const BLOCK_LISTS = [
        NodeType::Document, NodeType::BlockQuote, NodeType::ListNode, NodeType::ListItem, NodeType::Div, NodeType::Admonition,
        NodeType::Footnote, NodeType::Table, NodeType::TableRow, NodeType::FigureGroup, NodeType::Section,
    ];

    /**
     * @var array<string, int> The written end offset of each expected inline node, by `RepairTrace::packPath()`.
     */
    private array $nodeEnds = [];

    /**
     * The source the expected nodes were written in, or null.
     */
    private ?string $source = null;

    /**
     * The number of asks so far.
     */
    private int $asked = 0;

    /**
     * The type of the node whose content a probe compares: it owns the probe's paragraph (carve-js `probeRound`).
     */
    private ?NodeType $probed = null;

    /**
     * @var array<string, array<int, true>> The asks of `askFirst()`: the first character of a node that did not form.
     */
    private array $firsts = [];

    /**
     * @var array<string, array<int, true>> The asks of `matchPlain()`: a character the parse reads otherwise than the text.
     */
    private array $differs = [];

    /**
     * C2-W-125: a content in this list closed early and its closer was asked; behind it the parse is read again in
     * the next round, so no difference there asks (carve-js `Check.cut`).
     */
    private bool $cut = false;

    /**
     * @var array<int, array{string, int}> The `=` of each node whose braced spelling read as an attribute block.
     */
    private array $attributeKeys = [];

    private NodeRead $read;

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $root
     * @param array<string, array<int, true>> $escapes
     */
    private function __construct(private Node|array $root, private array $escapes)
    {
        $this->read = new NodeRead();
    }

    /**
     * @param-out array<string, array<int, true>> $firsts
     * @param-out array<string, array<int, true>> $differs
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $expected
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $actual
     * @param array<string, array<int, true>> $escapes
     * @param array{
     *     source?: string,
     *     nodes?: array<int, array{string, string, int, int}>,
     *     ranges?: array<string, array{int, int}>
     * } $candidate
     * @param \MarkupCarve\Carve\Ast\NodeType|string|null $probed
     * @param array<string, array<int, true>>|null $firsts Set to the asks for the first character of a node that did
     *   not form.
     * @param array<string, array<int, true>> $differs Set to the escapes of characters the read-back spelled
     *   otherwise, which the round adds as reported kinds.
     * @param array<string, array<int, true>> $keys Set to the `=` of each node whose braced spelling read as an
     *   attribute block (C2-W-125, case nine), which the round asks only where no other repair applies.
     * @param array<array{string, int}> $stops Inline sibling lists the comparison stopped before finishing.
     *
     * @return array<string, array<int, true>>
     */
    public static function inspect(
        Node|array $expected,
        Node|array $actual,
        array $escapes,
        array $candidate = [],
        NodeType|string|null $probed = null,
        ?array &$firsts = null,
        array &$differs = [],
        array &$keys = [],
        array &$stops = [],
    ): array {
        $comparison = new self($expected, $escapes);
        $comparison->probed = is_string($probed) ? NodeType::tryFrom($probed) : $probed;
        foreach ($candidate['ranges'] ?? [] as $path => [$start]) {
            $comparison->starts[$path] = $start;
        }
        foreach ($candidate['nodes'] ?? [] as [$path, , $start, $end]) {
            $comparison->nodeStarts[$path] = $start;
            $comparison->nodeEnds[$path] = $end;
        }
        $comparison->source = $candidate['source'] ?? null;
        $comparison->children($expected, $actual, '', null);
        $keys = [];
        foreach ($comparison->attributeKeys as [$path, $at]) {
            if (!isset($escapes[$path][$at])) {
                $keys[$path][$at] = true;
            }
        }
        $firsts = $comparison->firsts;
        $differs = $comparison->differs;
        $stops = $comparison->stops;

        return $comparison->asks;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $expected
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $actual
     * @param \MarkupCarve\Carve\Ast\NodeType|null $owner
     * @param string $path
     */
    private function children(Node|array $expected, Node|array $actual, string $path, ?NodeType $owner): void
    {
        $want = $this->read->childList($expected);
        $have = $this->read->childList($actual);
        $count = count($want);
        $i = 0;
        $j = 0;
        $vi = 0;
        $aj = 0;
        while ($i < $count) {
            $node = $want[$i];
            $nodePath = $path . '/children/' . $i;
            $type = $this->read->kind($node);
            $more = $type === NodeType::Text
                ? $this->matchText($node, $have, $nodePath, $owner, $i, $j, $vi, $aj, $i + 1 === $count ? $path : null, $want)
                : $this->matchNode($node, $have, $nodePath, $type, $i, $j, $aj, $want, $path);
            if (!$more && $type === NodeType::Text) {
                $this->keyBehindText($want, $have, $path, $nodePath, $i, $j, $aj);
            }
            if (!$more && !$this->resync($want, $have, $path, $i, $j)) {
                $this->recordStop($expected, $path, $i, $count);

                return;
            }
            if (!$more) {
                $vi = 0;
                $aj = 0;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $owner
     * @param string $path
     * @param int $index
     * @param int $count
     */
    private function recordStop(Node|array $owner, string $path, int $index, int $count): void
    {
        if ($index + 1 < $count && !$this->read->isAny($owner, self::BLOCK_LISTS)) {
            $this->stops[] = [$path . '/children/', $index];
        }
    }

    /**
     * After a mismatch, resume at the next expected node of the line at whose written start a parsed node starts,
     * behind the parsed node that failed, so one round reports the later deviations too (C2-W-088).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $want
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $have
     * @param int $j
     * @param int $i
     * @param string $path
     */
    private function resync(array $want, array $have, string $path, int &$i, int &$j): bool
    {
        $failedEnd = $this->offset($have[$j] ?? null, 1);
        if ($failedEnd === null) {
            return false;
        }
        $count = count($want);
        $children = RepairTrace::packPath($path . '/children/');
        for ($k = $i + 1, $next = $j; $k < $count; $k++) {
            $type = $this->read->kind($want[$k]);
            if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                return false;
            }
            $start = $this->nodeStarts[$children . $k] ?? $this->starts[$path . '/children/' . $k] ?? null;
            if ($start === null || $start < $failedEnd) {
                continue;
            }
            while (isset($have[$next]) && ($this->offset($have[$next], 0) ?? -1) < $start) {
                $next++;
            }
            if ($this->offset($have[$next] ?? null, 0) === $start) {
                $i = $k;
                $j = $next;

                return true;
            }
        }

        return false;
    }

    /**
     * Whether a parsed node starting at `$start` starts where an expected sibling behind `$i` was written.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $want
     * @param string $parent
     * @param int $i
     * @param int|null $start
     */
    private function laterSibling(array $want, string $parent, int $i, ?int $start): bool
    {
        if ($start === null) {
            return false;
        }
        $children = RepairTrace::packPath($parent . '/children/');
        $own = $this->nodeStarts[$children . $i] ?? $this->starts[$parent . '/children/' . $i] ?? null;
        if ($own === null || $own === $start) {
            return false;
        }
        for ($k = $i + 1, $count = count($want); $k < $count; $k++) {
            if (($this->nodeStarts[$children . $k] ?? $this->starts[$parent . '/children/' . $k] ?? null) === $start) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asks for the first character of the first text in a node's content.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     * @param bool $bracedOnly Only where that character is the brace of a braced opener.
     */
    private function askFirst(Node|array $node, string $path, bool $bracedOnly = false): void
    {
        foreach ($this->read->childList($node) as $index => $child) {
            $at = $path . '/children/' . $index;
            if ($this->read->is($child, NodeType::Text)) {
                $value = $this->read->value($child);
                if ($bracedOnly && !($value !== '' && $value[0] === '{' && Text::isPunct($value[1] ?? 'a'))) {
                    return;
                }
                $this->ask($at, 0);
                if (isset($this->asks[$at][0])) {
                    $this->firsts[$at][0] = true;
                }

                return;
            }
            $this->askFirst($child, $at, $bracedOnly);

            return;
        }
    }

    /**
     * The parse holds more text where the node behind a text was written: case nine of C2-W-125 may apply to that node.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $want
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $have
     * @param string $path
     * @param string $textPath
     * @param int $i
     * @param int $j
     * @param int $aj
     */
    private function keyBehindText(array $want, array $have, string $path, string $textPath, int $i, int $j, int $aj): void
    {
        if ($aj > 0 && isset($want[$i]) && $textPath !== $path . '/children/' . $i) {
            $this->askAttributeKey($want[$i], $path . '/children/' . $i, $have[$j] ?? null, $aj);
        }
    }

    /**
     * C2-W-125, case nine: the parse holds the node's braced spelling as a valid attribute block (C2-I-043). A key that
     * starts with `_` is valid only with a value (C2-I-031), so the `=` behind the key characters of the content takes
     * the backslash: an underline of `=.` is `{_\=._}`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $other The parsed node where the node was written.
     * @param int $aj Where the node's spelling starts in `$other`.
     */
    private function askAttributeKey(Node|array $node, string $path, Node|array|null $other, int $aj): bool
    {
        $first = $this->read->childList($node)[0] ?? null;
        $parsed = $this->read->is($other, NodeType::Text) ? $this->read->value($other) : '';
        $firstValue = $this->read->is($first, NodeType::Text) ? $this->read->string($first, 'value') : null;
        if ($firstValue === null || ($parsed[$aj] ?? '') !== '{') {
            return false;
        }
        if (AttributeParser::read($parsed, $aj, strlen($parsed), new Attrs()) < 0) {
            return false;
        }
        $equals = strspn($firstValue, Tables::ATTR_KEY_REST);
        if (($firstValue[$equals] ?? '') !== '=') {
            return false;
        }
        $this->attributeKeys[] = [$path . '/children/0', $equals];

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     * @param int $key
     */
    private function offset(Node|array|null $node, int $key): ?int
    {
        $pos = $this->read->offsets($node);

        return $pos === null ? null : $pos[$key];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $have
     * @param int $aj
     * @param int $j
     * @param int $i
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $want The expected siblings.
     * @param string $parent The path of their parent.
     */
    private function matchNode(
        Node|array $node,
        array $have,
        string $path,
        ?NodeType $type,
        int &$i,
        int &$j,
        int &$aj,
        array $want = [],
        string $parent = '',
    ): bool {
        $other = $have[$j] ?? null;
        if ($type === null || !$this->read->is($other, $type) || $aj !== 0) {
            $found = null;
            $limit = min(count($have), $j + 16);
            for ($next = $j + 1; $next < $limit; $next++) {
                if ($type !== null && $this->read->is($have[$next] ?? null, $type)) {
                    $found = $next;

                    break;
                }
            }
            if ($found !== null && $this->laterSibling($want, $parent, $i, $this->offset($have[$found], 0))) {
                // The parsed node is a later sibling's: this node did not form, and its own content is compared with
                // nothing, so only its first character is asked (C2-W-088).
                $this->askFirst($node, $path);
                $found = null;
            } elseif ($found === null && $limit === count($have) && !$this->askAttributeKey($node, $path, $other, $aj)) {
                // The parse holds no node of the type behind: where the content starts with a braced opener, that
                // opener is the one that kept the node from forming.
                $this->askFirst($node, $path, true);
            }
            if ($found === null) {
                return false;
            }
            $j = $found;
            $aj = 0;
            $other = $have[$j];
        }
        if ($other === null) {
            return false;
        }
        $outer = $this->cut;
        $this->cut = false;
        $asked = $this->asked;
        $this->children($node, $other, $path, $this->probed !== null && $path === '/children/0' ? $this->probed : $type);
        // C2-W-125: a bracketed content that read on or ended early was repaired inside; behind it the parse is read
        // again in the next round (carve-js `matchNode`).
        $cut = $this->asked > $asked && self::closer($type) === ']' && $this->extentDiffers($path, $other);
        $this->cut = $cut || (self::closer($type) !== '' ? $this->cut || $outer : $outer);
        $i++;
        $j++;

        return true;
    }
}

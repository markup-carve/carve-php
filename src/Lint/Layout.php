<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;

/**
 * The few facts of the source layout (`source-layout.md`) that lint reads, measured from the source on demand: the marker
 * and content columns of an item, a description or a footnote (C2-L-016 to C2-L-018), the blank lines after a block
 * (C2-L-026), the form of a table (C2-L-023) and the raw reference of a link (C2-L-022).
 *
 * @internal
 */
final class Layout
{
    /**
     * @var int
     */
    private const TAB_STOP = 4;

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node> The nodes by path, in tree order.
     */
    private array $nodes = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\NodeType> The kind of each span measured without a node, by path.
     */
    private array $kinds = [];

    /**
     * @var array<string, array{0: int, 1: int}> The byte range of each span measured without a node, by path.
     */
    private array $spans = [];

    /**
     * @var array<string, int> The open quotes with marks of a node, by path, when there are any.
     */
    private array $quotes = [];

    /**
     * @var array<string, string> The parent path of a node, by path.
     */
    private array $parents = [];

    /**
     * @var array<string, string> C2-L-022: the `rawRef` of the source-layout record, by path.
     */
    private array $rawRefs = [];

    public function __construct(private string $s)
    {
    }

    /**
     * @param array<mixed> $entries The node entries of the source-layout record.
     *
     * @return void
     */
    public function rawRefs(array $entries): void
    {
        foreach ($entries as $entry) {
            if (is_array($entry) && is_string($entry['rawRef'] ?? null) && is_string($entry['path'] ?? null)) {
                $this->rawRefs[$entry['path']] = $entry['rawRef'];
            }
        }
    }

    /**
     * The number of quote prefixes in the source coordinates of a node.
     */
    public function quoteDepth(string $path): int
    {
        return $this->quotes[$path] ?? 0;
    }

    public function startOffset(string $path): ?int
    {
        $node = $this->nodes[$path] ?? null;

        return $node === null ? $this->spans[$path][0] ?? null : Support::pos($node)?->startOffset;
    }

    public function endOffset(string $path): ?int
    {
        $node = $this->nodes[$path] ?? null;

        return $node === null ? $this->spans[$path][1] ?? null : Support::pos($node)?->endOffset;
    }

    private function kind(string $path): ?NodeType
    {
        return isset($this->nodes[$path]) ? $this->nodes[$path]->type() : $this->kinds[$path] ?? null;
    }

    /**
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $quotes
     * @param string $parent
     *
     * @return void
     */
    public function register(string $path, Node $node, int $quotes, string $parent): void
    {
        // The kind and range are read from the node when asked: a copy per node doubled the lint peak (#6776).
        $this->nodes[$path] = $node;
        if ($quotes > 0) {
            $this->quotes[$path] = $quotes;
        }
        $this->parents[$path] = $parent;
    }

    /**
     * A node the layout builder measures before any tree exists: its kind and byte range only.
     */
    public function registerSpan(string $path, NodeType $kind, int $start, int $end, int $quotes): void
    {
        $this->kinds[$path] = $kind;
        $this->spans[$path] = [$start, $end];
        if ($quotes > 0) {
            $this->quotes[$path] = $quotes;
        }
        $this->parents[$path] = '';
    }

    public function node(string $path): ?Node
    {
        return $this->nodes[$path] ?? null;
    }

    public function parent(string $path): string
    {
        return $this->parents[$path] ?? '';
    }

    /**
     * The registered nodes by path, in the order they were registered.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    public function markerColumn(string $path): ?int
    {
        $kind = $this->kind($path);
        $quotes = $this->quotes[$path] ?? 0;
        $start = $this->startOffset($path);
        if ($start === null || !in_array($kind, [NodeType::ListItem, NodeType::DefinitionDescription, NodeType::Footnote], true)) {
            return null;
        }

        return $this->columnOf($start, $quotes);
    }

    public function contentColumn(string $path): ?int
    {
        $quotes = $this->quotes[$path] ?? 0;
        $start = $this->startOffset($path);
        if ($start === null) {
            return null;
        }
        $end = $this->lineEnd($start);
        $content = match ($this->kind($path)) {
            NodeType::ListItem => $this->itemContent($start, $end),
            NodeType::DefinitionDescription => $this->s[$start] === ':' && ($this->s[$start + 1] ?? '') !== ':'
                ? $this->afterSpace($start + 1, $end, 1) : -1,
            NodeType::Footnote => $this->footnoteContent($start, $end),
            default => -1,
        };
        $content = $content < 0 ? $end : $this->skipSpaces($content, $end);
        if ($content >= $end) {
            return null;
        }

        return $this->columnOf($content, $quotes);
    }

    /**
     * C2-L-026: the blank lines after a block, inside its quotes, up to the end of its parent.
     *
     * @param string $path
     *
     * @return int
     */
    public function blankLinesAfter(string $path): int
    {
        $quotes = $this->quotes[$path] ?? 0;
        $end = $this->endOffset($path);
        $limit = $this->endOffset($this->parents[$path] ?? '') ?? strlen($this->s);
        if ($end === null) {
            return 0;
        }
        $count = 0;
        $feed = strpos($this->s, "\n", $end);
        $length = strlen($this->s);
        while ($feed !== false && $feed + 1 < $length) {
            $start = $feed + 1;
            if ($start >= $limit || !$this->blankInside($start, $this->lineEnd($start), $quotes)) {
                break;
            }
            $count++;
            $feed = strpos($this->s, "\n", $start);
        }

        return $count;
    }

    /**
     * C2-L-023: `pipe`, `csv` or `tsv`.
     *
     * @param string $path
     *
     * @return string|null
     */
    public function sourceFormat(string $path): ?string
    {
        $start = $this->startOffset($path);
        if ($start === null || $this->kind($path) !== NodeType::Table) {
            return null;
        }
        $at = $start;
        $n = strlen($this->s);
        while ($at < $n) {
            $p = $at + strspn($this->s, " \t>", $at);
            if ($p < $n && $this->s[$p] === '|') {
                return 'pipe';
            }
            if ($p < $n && ($this->s[$p] === '`' || $this->s[$p] === '~')) {
                $run = strspn($this->s, $this->s[$p], $p);

                return str_starts_with(ltrim(substr($this->s, $p + $run, 4)), 'tsv') ? 'tsv' : 'csv';
            }
            $feed = strpos($this->s, "\n", $at);
            if ($feed === false) {
                break;
            }
            $at = $feed + 1;
        }

        return 'pipe';
    }

    /**
     * C2-L-022: the reference of a link or an image as typed, from the source-layout record.
     *
     * @param string $path
     *
     * @return string|null
     */
    public function rawRef(string $path): ?string
    {
        return $this->rawRefs[$path] ?? null;
    }

    /**
     * C2-B-027, C2-L-051: a task mark is item text, so it does not move the content column.
     */
    private function itemContent(int $start, int $end): int
    {
        $ch = $this->s[$start] ?? '';
        if ($ch === '-' || $ch === '*') {
            $content = $this->afterSpace($this->braceBlocksEnd($start + 1, $end), $end, 1);
        } else {
            $p = $start;
            $p += strspn($this->s, ctype_digit($ch) ? '0123456789' : 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', $p);
            if ($p >= $end || ($this->s[$p] !== '.' && $this->s[$p] !== ')')) {
                return -1;
            }
            $spaces = $this->s[$p] === '.' && $p > $start && ctype_upper($ch) ? 2 : 1;
            $content = $this->afterSpace($this->braceBlocksEnd($p + 1, $end), $end, $spaces);
        }

        return $content;
    }

    private function footnoteContent(int $start, int $end): int
    {
        if (!str_starts_with(substr($this->s, $start, 2), '[^')) {
            return -1;
        }
        $close = strpos($this->s, ']:', $start);

        return $close === false || $close >= $end ? -1 : $this->afterSpace($close + 2, $end, 1);
    }

    private function braceBlocksEnd(int $p, int $end): int
    {
        while ($p < $end && $this->s[$p] === '{') {
            $after = AttributeParser::read($this->s, $p, $end, new Attrs());
            if ($after <= $p) {
                $close = strpos($this->s, '}', $p);
                $after = $close === false || $close >= $end ? $p : $close + 1;
            }
            if ($after === $p) {
                break;
            }
            $p = $after;
        }

        return $p;
    }

    /**
     * The offset behind the space a marker needs, the end of the line when nothing follows, or -1.
     *
     * @param int $p
     * @param int $end
     * @param int $spaces
     *
     * @return int
     */
    private function afterSpace(int $p, int $end, int $spaces): int
    {
        if ($p >= $end) {
            return $end;
        }
        $run = strspn($this->s, " \t", $p, $end - $p);

        return $run >= $spaces || $p + $run >= $end ? $p + min($run, $spaces) : -1;
    }

    private function skipSpaces(int $p, int $end): int
    {
        return $p + strspn($this->s, " \t", $p, max(0, $end - $p));
    }

    private function lineStart(int $pos): int
    {
        if ($pos <= 0) {
            return 0;
        }
        $feed = strrpos($this->s, "\n", $pos - 1 - strlen($this->s));

        return $feed === false ? 0 : $feed + 1;
    }

    /**
     * The offset of the opener itself, behind the attribute lines a block starts with.
     */
    public function openerStart(int $start, int $quotes): int
    {
        $s = $this->s;
        $at = $start;
        $sawAttribute = false;
        while (($s[$at] ?? '') === '{' || ($sawAttribute && substr($s, $at, 2) === '%%')) {
            $sawAttribute = true;
            $end = strpos($s, "\n", $at);
            if ($end === false) {
                return $start;
            }
            $at = $end + 1;
            $at += strspn($s, " \t", $at);
            for ($left = $quotes; $left > 0 && ($s[$at] ?? '') === '>'; $left--) {
                $at++;
                $at += strspn($s, " \t", $at);
            }
        }

        return $at;
    }

    /**
     * The opening line without its line ending (C2-B-010) or trailing horizontal padding.
     */
    public function openerText(int $start): string
    {
        $end = $this->lineEnd($start);
        // Div placement rules match the same metadata as with an attribute line above.
        if (($this->s[$start] ?? '') === ':') {
            $info = LineShapes::div($this->s, $start, $end);
            if ($info !== null && $info->attributesStart >= 0) {
                $end = $info->attributesStart;
            }
        }

        return rtrim(substr($this->s, $start, $end - $start), " \t");
    }

    private function lineEnd(int $pos): int
    {
        $feed = strpos($this->s, "\n", $pos);
        if ($feed === false) {
            return strlen($this->s);
        }

        return $feed > $pos && $this->s[$feed - 1] === "\r" ? $feed - 1 : $feed;
    }

    /**
     * C2-B-003: at most `quotes` quote marks, each with its one space. On a marker line they can stand behind the markers
     * of the containers around them.
     *
     * @param int $start
     * @param int $end
     * @param int $quotes
     *
     * @return array{0: int, 1: int, 2: int, 3: int} Offset, column, the column that counts as 0, marks read.
     */
    private function prefix(int $start, int $end, int $quotes): array
    {
        $pos = $start === 0 && str_starts_with($this->s, "\u{FEFF}") ? 3 : $start;
        $column = 0;
        $origin = 0;
        $marks = 0;
        while ($marks < $quotes) {
            $p = $pos;
            $c = $column;
            while ($p < $end && ($this->s[$p] === ' ' || $this->s[$p] === "\t")) {
                $c = self::advance($c, $this->s[$p++]);
            }
            if ($p >= $end) {
                break;
            }
            if ($this->s[$p] !== '>') {
                $content = $this->markerContent($p, $end);
                if ($content <= $p) {
                    break;
                }
                [$pos, $column] = [$content, $this->advanceTo($c, $p, $content)];

                continue;
            }
            $p++;
            $c++;
            if ($p < $end && $this->s[$p] === ' ') {
                $p++;
                $c++;
            }
            [$pos, $column, $origin] = [$p, $c, $c];
            $marks++;
        }

        return [$pos, $column, $origin, $marks];
    }

    /**
     * The zero-based column of an offset inside its open quotes; columns count code points, tab stops from the line start.
     *
     * @param int $offset
     * @param int $quotes
     *
     * @return int
     */
    public function columnOf(int $offset, int $quotes): int
    {
        [$pos, $column, $origin] = $this->prefix($this->lineStart($offset), $offset, $quotes);

        return $this->advanceTo($column, $pos, $offset) - $origin;
    }

    /**
     * The offset behind the marker of an item, a description or a footnote and the task box of an item, or -1.
     */
    private function markerContent(int $start, int $end): int
    {
        if ($this->s[$start] === ':') {
            return $this->afterSpace($start + 1, $end, 1);
        }
        if ($this->s[$start] === '[') {
            return $this->footnoteContent($start, $end);
        }
        $content = $this->itemContent($start, $end);

        return $content > $start && preg_match('/\G[ \t]*\[[ xX_\-\/!>?]\][ \t]/', $this->s, $box, 0, $content) === 1
            ? $content + strlen($box[0]) : $content;
    }

    private function advanceTo(int $column, int $from, int $to): int
    {
        for (; $from < $to; $from++) {
            if ((ord($this->s[$from]) & 0xC0) !== 0x80) {
                $column = self::advance($column, $this->s[$from]);
            }
        }

        return $column;
    }

    private function blankInside(int $start, int $end, int $quotes): bool
    {
        [$pos, , , $marks] = $this->prefix($start, $end, $quotes);

        return $marks === $quotes && $this->skipSpaces($pos, $end) >= $end;
    }

    private static function advance(int $column, string $ch): int
    {
        return $ch === "\t" ? $column + self::TAB_STOP - ($column % self::TAB_STOP) : $column + 1;
    }
}

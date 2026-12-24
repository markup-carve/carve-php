<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Generator;
use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Generated\Tables;
use function strlen;

/**
 * C2-W-138: the places in the source of one node that give a key a decoded value.
 *
 * @internal
 */
final readonly class WrittenAttributes
{
    /**
     * What stands between the attribute lines of a block in a quote.
     *
     * @var string
     */
    private const MARGIN = " \t\r\n>";

    public function __construct(private string $text)
    {
    }

    /**
     * Each place in source order.
     *
     * @return \Generator<\MarkupCarve\Carve\Html\WrittenAttribute>
     */
    public function of(string $name, string $value): Generator
    {
        foreach ($this->blocks() as [$open, $close]) {
            yield from $this->inBlock($open, $close, $name, $value);
        }
    }

    /**
     * The last place where the node itself gives the key the value: in its attribute lines, behind an inline node or in the
     * opener of a block. An equal attribute in its content belongs to another node or is text.
     *
     * @param string $name
     * @param string $value
     * @param list<array{int, int}> $children The places of its child nodes.
     * @param bool $literal Whether the node ends with literal text.
     */
    public function own(string $name, string $value, array $children, bool $literal): ?ByteRange
    {
        sort($children);
        $first = null;
        $own = [];
        $next = 0;
        foreach ($this->of($name, $value) as $place) {
            $first ??= $place;
            while (($children[$next][1] ?? PHP_INT_MAX) <= $place->from) {
                $next++;
            }
            if (($children[$next][0] ?? PHP_INT_MAX) > $place->from) {
                $own[] = $place;
            }
        }
        // The loss of a list item or a table cell is reported at its list or table.
        $found = $own === [] ? $first : $this->preferred(array_reverse($own), $literal);

        return $found === null ? $this->named($name, $value) : new ByteRange($found->from, $found->to);
    }

    /**
     * The name in the text where no block of the text reads as attributes, as behind a brace of a destination or beside the
     * alignment of a cell.
     */
    private function named(string $name, string $value): ?ByteRange
    {
        $at = $name === '' ? false : stripos($this->text, $name);

        return $at === false ? null : new ByteRange($at, $at + strlen($name . ($value === '' ? '' : '=' . $value)));
    }

    /**
     * @param non-empty-list<\MarkupCarve\Carve\Html\WrittenAttribute> $own The last place first.
     * @param bool $literal
     */
    private function preferred(array $own, bool $literal): WrittenAttribute
    {
        [$lead, $trailing] = $this->edges();
        $start = $lead + strspn($this->text, self::MARGIN, $lead);
        $line = $start + strcspn($this->text, "\n", $start);
        $rank = static fn (WrittenAttribute $place): int => match (true) {
            $place->open < $lead => 0,
            !$literal && $place->open >= $trailing => 1,
            $place->open < $line => 2,
            default => 3,
        };
        $ranks = array_map($rank, $own);

        return $own[(int)array_search(min($ranks), $ranks, true)];
    }

    /**
     * @return \Generator<\MarkupCarve\Carve\Html\WrittenAttribute>
     */
    private function inBlock(int $open, int $close, string $name, string $value): Generator
    {
        $text = $this->text;
        $at = $open + 1;
        while ($at < $close - 1) {
            $at += strspn($text, ' ', $at);
            $from = $at;
            $at += strcspn($text, ' =}', $at);
            $key = strtolower(substr($text, $from, $at - $from));
            $decoded = '';
            $valueFrom = null;
            if ($text[$at] === '=') {
                $at++;
                $valueFrom = $at;
                if ($text[$at] === '"' || $text[$at] === "'") {
                    $valueFrom++;
                    $at = AttributeParser::quoted($text, $at, $close, $decoded);
                } else {
                    $at += strcspn($text, Tables::ATTR_UNQUOTED_VALUE_EXCLUDED, $at);
                    $decoded = substr($text, $valueFrom, $at - $valueFrom);
                }
            }
            if ($key === $name && $decoded === $value) {
                yield new WrittenAttribute($from, $at, $valueFrom, $open);
            }
            if ($at === $from) {
                $at++;
            }
        }
    }

    /**
     * The attribute blocks in the text, each with its end.
     *
     * @return \Generator<array{int, int}>
     */
    private function blocks(): Generator
    {
        $memo = new AttributeMemo();
        $end = strlen($this->text);
        $open = strpos($this->text, '{');
        while ($open !== false) {
            $close = AttributeParser::read($this->text, $open, $end, new Attrs(), true, $memo);
            if ($close >= 0) {
                yield [$open, $close];
            }
            $open = strpos($this->text, '{', $close < 0 ? $open + 1 : $close);
        }
    }

    /**
     * The end of the attribute lines that the text starts with, and the start of the attribute blocks that it ends with.
     *
     * @return array{int, int}
     */
    private function edges(): array
    {
        $lead = 0;
        $leads = true;
        $run = 0;
        $previous = -1;
        foreach ($this->blocks() as [$open, $close]) {
            $leads = $leads && $lead + strspn($this->text, self::MARGIN, $lead) === $open;
            $lead = $leads ? $close : $lead;
            $run = $open === $previous ? $run : $open;
            $previous = $close;
        }
        $end = strlen($this->text);

        return [$lead, $previous === $end ? $run : $end];
    }
}

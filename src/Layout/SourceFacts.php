<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Lint\Layout as LintLayout;
use function is_array;
use function is_int;
use function strlen;

/**
 * The layout facts a record measures from the source bytes of one node, whichever tree form holds the node, and the
 * entry each node gives (C2-L-047 to C2-L-054).
 *
 * @phpstan-type ParserFact mixed
 *
 * @internal
 */
final class SourceFacts
{
    /**
     * C2-L-047: the types that exist only inside a container and still have the blank-line facts.
     *
     * @var array<string, true>
     */
    public const OWN_BLANKS = [
        NodeType::ListItem->value => true,
        NodeType::DefinitionTerm->value => true,
        NodeType::DefinitionDescription->value => true,
        NodeType::Caption->value => true,
    ];

    /**
     * The types whose `children` are a list of blocks (C2-A-051); a caption is read apart, its blocks have no facts.
     *
     * @var array<string, true>
     */
    public const BLOCK_PARENTS = [
        NodeType::Document->value => true,
        NodeType::BlockQuote->value => true,
        NodeType::ListItem->value => true,
        NodeType::DefinitionDescription->value => true,
        NodeType::Footnote->value => true,
        NodeType::Div->value => true,
        NodeType::Admonition->value => true,
        NodeType::Directive->value => true,
        NodeType::FigureGroup->value => true,
        NodeType::Section->value => true,
        NodeType::BlockExtension->value => true,
    ];

    /**
     * The marker each marked block opens with; a definition marker ends in its metadata separator.
     *
     * @var array<string, string>
     */
    private const MARKERS = [
        NodeType::Heading->value => '/\G[\#=]+/',
        NodeType::DefinitionTerm->value => '/\G::/',
        NodeType::DefinitionDescription->value => '/\G:/',
        NodeType::ListItem->value => '/\G(?:[-*+.]|[0-9A-Za-z]+[.)])/',
        NodeType::Footnote->value => self::DEFINITION_MARKER,
        NodeType::LinkReferenceDefinition->value => self::DEFINITION_MARKER,
        NodeType::AbbreviationDef->value => '/\G\*\[[^\]\n]+\]:/',
    ];

    /**
     * @var string
     */
    private const DEFINITION_MARKER = '/\G\[[^\]\n]+\]:/';

    /**
     * The types with source facts of their own (C2-L-047); a code block or comment adds them to the marked blocks.
     *
     * @var array<string, string|true>
     */
    private const FACT_TYPES = self::MARKERS + [NodeType::CodeBlock->value => true, NodeType::Comment->value => true];

    /**
     * The types with an entry even without parser facts or blank lines.
     *
     * @var array<string, string|true>
     */
    public const MEASURED = self::FACT_TYPES + [NodeType::TableCell->value => true, NodeType::Caption->value => true];

    /**
     * The types whose content column the measure registers; their entry asks whether a paragraph holds an offset.
     *
     * @var array<string, true>
     */
    public const CONTENT_COLUMN = [
        NodeType::ListItem->value => true,
        NodeType::DefinitionDescription->value => true,
        NodeType::Footnote->value => true,
    ];

    /**
     * The entries in walk order.
     *
     * @var array<int, array<string, ParserFact>>
     */
    public array $entries = [];

    private LintLayout $measure;

    /**
     * Region lines of effective plus forms by start offset: true for an indented line, false for a line that is none.
     *
     * @var array<int, bool>
     */
    private array $plusLine = [];

    public function __construct(public readonly SourceLines $lines)
    {
        $this->measure = new LintLayout($lines->s);
    }

    /**
     * C2-L-052: an effective plus reads its region lines with the host prefix. Its plus line, or the line merged into
     * a marker line, is no continuation line; every other region line is indented.
     *
     * @param array<\MarkupCarve\Carve\Block\PlusEvent> $events
     */
    public function plusLines(array $events): void
    {
        foreach ($events as $event) {
            if ($event->refused !== null) {
                continue;
            }
            $this->plusLine[$event->ls] = false;
            foreach ($event->lines as $k => [$ls]) {
                $this->plusLine[$ls] = !($event->marker && $k === 0);
            }
        }
    }

    /**
     * The record of the walked entries (C2-L-056 for the encoding).
     *
     * @return array{
     *     version: int,
     *     encoding: string,
     *     source: string,
     *     lineEndings: string,
     *     bom: bool,
     *     nodes: array<int, array<string, ParserFact>>,
     * }
     */
    public function record(): array
    {
        $source = $this->lines->s;
        $utf8 = mb_check_encoding($source, 'UTF-8');

        return [
            'version' => 2,
            'encoding' => $utf8 ? 'utf-8' : 'base64',
            'source' => $utf8 ? $source : base64_encode($source),
            'lineEndings' => $this->lines->lineEndings(),
            'bom' => str_starts_with($source, "\u{FEFF}"),
            'nodes' => $this->entries,
        ];
    }

    /**
     * Adds the entry of one node, if it has any fact.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType|null $kind
     * @param int $start
     * @param int $end
     * @param array<string, ParserFact> $facts The facts the parser recorded.
     * @param string $path
     * @param array{0: int, 1: int}|null $blanks The floor and the limit of the blank lines around a block, or null.
     * @param int $quotes The open quotes of `>` lines.
     * @param (\Closure(int): bool)|null $paragraphAt For a `CONTENT_COLUMN` type: whether a paragraph inside the
     *   node holds a source offset.
     * @param array<string, ParserFact> $cellParagraphFacts For a table cell: the parser facts of its paragraph.
     */
    public function entry(
        ?NodeType $kind,
        int $start,
        int $end,
        array $facts,
        string $path,
        ?array $blanks,
        int $quotes,
        ?Closure $paragraphAt = null,
        array $cellParagraphFacts = [],
    ): void {
        $nodeStart = $start;
        $nodeEnd = $end;
        [$start, $end] = $this->range($start, $end, $facts);
        unset($facts['startOffset'], $facts['endOffset'], $facts['contentEnd']);
        if (is_int($facts['refEnd'] ?? null)) {
            // C2-L-049: from the opening bracket, without the `!` of an image.
            $from = $nodeStart + ($kind === NodeType::Image ? 1 : 0);
            $facts = ['rawRef' => $this->lines->joined($from, $facts['refEnd'], $quotes)] + $facts;
        }
        unset($facts['refEnd'], $facts['wrapAt'], $facts['spansRows'], $facts['spansCols'], $facts['cellWraps']);
        unset($facts['parsedSnippetUse'], $facts['parsedSnippetDefinition']);
        if ($kind !== null && isset(self::FACT_TYPES[$kind->value]) && $nodeStart >= 0 && $nodeEnd >= 0) {
            $facts += $this->sourceFacts($kind, $nodeStart, $nodeEnd, $path, $quotes, $paragraphAt);
        }
        if ($kind === NodeType::TableCell) {
            $facts += $this->wraps($cellParagraphFacts, $path);
        }
        if ($kind === NodeType::Caption) {
            // C2-L-054: a parse gives every caption the attachment `preceding`.
            $facts['attachment'] = 'preceding';
        }
        if ($blanks !== null && $start >= 0) {
            $facts += $this->blankLines($kind, $start, $end, $blanks, $quotes);
        }
        if ($start < 0 || $facts === []) {
            return;
        }
        $this->entries[] = ['path' => $path, 'startOffset' => $start, 'endOffset' => $end] + $facts;
    }

    /**
     * C2-L-013: the range of the entry; a joined row or cell takes the one its parser facts give.
     *
     * @param int $start
     * @param int $end
     * @param array<string, ParserFact> $facts
     *
     * @return array{int, int}
     */
    private function range(int $start, int $end, array $facts): array
    {
        $from = $facts['startOffset'] ?? null;
        if (!is_int($from)) {
            return [$start, $end];
        }
        $to = $facts['endOffset'] ?? null;
        if (is_int($to)) {
            [$start, $end] = [$from, $to];
        }
        $content = $facts['contentEnd'] ?? null;
        if (is_int($content)) {
            [$start, $end] = [$from, $content + strspn($this->lines->s, " \t", $content)];
        }

        return [$start, $end];
    }

    /**
     * C2-L-047
     *
     * @param \MarkupCarve\Carve\Ast\NodeType|null $kind
     * @param int $start
     * @param int $end
     * @param array{0: int, 1: int} $blanks
     * @param int $quotes
     *
     * @return array{blankLinesBefore: int, blankLinesAfter: int}
     */
    private function blankLines(?NodeType $kind, int $start, int $end, array $blanks, int $quotes): array
    {
        $before = $this->lines->blankBefore($start, $blanks[0], $quotes);
        $after = $this->lines->blankAfter($end, $blanks[1], $kind === NodeType::BlockQuote ? $quotes + 1 : $quotes);
        if ($kind === NodeType::BlockQuote && $after === 0) {
            $after = $this->lines->blankAfter($end, $blanks[1], $quotes);
        }

        return ['blankLinesBefore' => $before, 'blankLinesAfter' => $after];
    }

    /**
     * Facts measured from source bytes, including the required continuation style of C2-L-052.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     * @param int $start
     * @param int $end
     * @param string $path
     * @param int $quotes
     * @param (\Closure(int): bool)|null $paragraphAt
     *
     * @return array<string, ParserFact>
     */
    private function sourceFacts(NodeType $kind, int $start, int $end, string $path, int $quotes, ?Closure $paragraphAt): array
    {
        $facts = [];
        if (isset(self::CONTENT_COLUMN[$kind->value])) {
            $this->measure->registerSpan($path, $kind, $start, $end, $quotes);
            $content = $this->measure->contentColumn($path);
            if ($content !== null) {
                $facts['contentColumn'] = $content;
            }
            $facts['continuationStyle'] = $this->continuationStyle($start, $end, $content, $quotes, $paragraphAt);
        }

        return $facts + $this->markerFacts($kind, $start, $quotes) + $this->fenceFacts($kind, $start, $end, $quotes)
            + $this->commentFacts($kind, $start, $quotes);
    }

    /**
     * @return array<string, ParserFact>
     */
    private function markerFacts(NodeType $kind, int $start, int $quotes): array
    {
        $source = $this->lines->s;
        $marker = self::MARKERS[$kind->value] ?? null;
        if ($marker === null || preg_match($marker, $source, $found, 0, $start) !== 1) {
            return [];
        }
        $firstEnd = $this->lines->lineEnd($start);
        $facts = ['markerRaw' => $found[0], 'markerColumn' => $this->measure->columnOf($start, $quotes)];
        if (
            $kind === NodeType::Footnote || $kind === NodeType::LinkReferenceDefinition
            || $kind === NodeType::AbbreviationDef
        ) {
            $after = $start + strlen($found[0]) - 1;
            $facts['metadataSeparatorRaw'] = ':' . substr(
                $source,
                $after + 1,
                strspn($source, " \t", $after + 1, max(0, $firstEnd - $after - 1)),
            );
        } elseif ($kind === NodeType::DefinitionTerm) {
            $after = $start + 2;
            $facts['metadataSeparatorRaw'] = substr($source, $after, strspn($source, " \t", $after, max(0, $firstEnd - $after)));
        }

        return $facts;
    }

    /**
     * @return array<string, ParserFact>
     */
    private function fenceFacts(NodeType $kind, int $start, int $end, int $quotes): array
    {
        $source = $this->lines->s;
        if ($kind !== NodeType::CodeBlock || !isset($source[$start]) || ($source[$start] !== '`' && $source[$start] !== '~')) {
            return [];
        }
        $char = $source[$start];
        $last = $this->lines->lineStart(max($start, $end - 1));
        $content = $this->lines->prefix($last, $end, $quotes)[0];
        $closer = trim(substr($source, $content, max(0, $end - $content)));

        return [
            'openerRaw' => str_repeat($char, strspn($source, $char, $start)),
            'closerRaw' => $closer !== '' && strspn($closer, $char) === strlen($closer) ? $closer : '',
        ];
    }

    /**
     * @return array<string, ParserFact>
     */
    private function commentFacts(NodeType $kind, int $start, int $quotes): array
    {
        if ($kind !== NodeType::Comment || $quotes <= 0) {
            return [];
        }
        $line = $this->lines->lineStart($start);
        [$prefix, $marks] = $this->lines->prefix($line, $start, $quotes);
        if ($marks === $quotes && $prefix > $line) {
            return ['markerColumn' => $this->measure->columnOf($prefix - 2, $quotes - 1)];
        }

        return [];
    }

    /**
     * @param int $start
     * @param int $end
     * @param int|null $column
     * @param int $quotes
     * @param (\Closure(int): bool)|null $paragraphAt
     */
    private function continuationStyle(int $start, int $end, ?int $column, int $quotes, ?Closure $paragraphAt): string
    {
        $source = $this->lines->s;
        $feed = strpos($source, "\n", $start);
        if ($feed === false || $feed >= $end || $column === null) {
            return 'marker-line';
        }
        $later = false;
        while ($feed !== false && $feed + 1 < $end) {
            $line = $feed + 1;
            $virtual = $this->plusLine[$line] ?? null;
            if ($virtual !== null) {
                $later = $later || $virtual;
                $feed = strpos($source, "\n", $line);

                continue;
            }
            $lineEnd = $this->lines->lineEnd($line);
            $at = $this->lines->prefix($line, $lineEnd, $quotes)[0];
            $at += strspn($source, " \t", $at, max(0, $lineEnd - $at));
            if ($at < $lineEnd) {
                $later = true;
                if ($this->measure->columnOf($at, $quotes) < $column && $paragraphAt !== null && $paragraphAt($at)) {
                    return 'lazy';
                }
            }
            $feed = strpos($source, "\n", $line);
        }
        if (!$later) {
            return 'marker-line';
        }
        for ($feed = strpos($source, "\n", $start); $feed !== false && $feed + 1 < $end; $feed = strpos($source, "\n", $feed + 1)) {
            if ($this->plusLine[$feed + 1] ?? false) {
                return 'indent';
            }
            $at = $this->lines->prefix($feed + 1, $this->lines->lineEnd($feed + 1), $quotes)[0];
            $at += strspn($source, " \t", $at);
            if ($this->measure->columnOf($at, $quotes) >= $column) {
                return 'indent';
            }
        }

        return 'none';
    }

    /**
     * C2-L-020, C2-L-048: the wraps of a cell, sorted by line, row and col; `row` only on a cell that spans rows, `col`
     * only on a cell that covers more than one column.
     *
     * @param array<string, ParserFact> $facts The parser facts of the cell's paragraph.
     * @param string $path
     *
     * @return array<string, ParserFact>
     */
    private function wraps(array $facts, string $path): array
    {
        $found = is_array($facts['cellWraps'] ?? null) ? $facts['cellWraps'] : [];
        if ($found === []) {
            return [];
        }
        // The fields a wrap keeps besides line, path and offset.
        $kept = array_filter([
            'row' => ($facts['spansRows'] ?? false) === true,
            'col' => ($facts['spansCols'] ?? false) === true,
        ]);
        $wraps = [];
        foreach ($found as $wrap) {
            if (!is_array($wrap) || !is_int($wrap['line'] ?? null) || !is_int($wrap['child'] ?? null)) {
                continue;
            }
            $child = $path . '/children/0/children/' . $wrap['child'];
            $entry = ['line' => $wrap['line'], 'path' => $child, 'offset' => $wrap['offset'] ?? 0];
            $wraps[] = $entry + array_intersect_key($wrap + ['row' => 0, 'col' => 0], $kept);
        }
        usort($wraps, fn (array $a, array $b): int => $this->wrapKey($a) <=> $this->wrapKey($b));

        return ['wraps' => $wraps];
    }

    /**
     * @param array<string, ParserFact> $wrap
     *
     * @return array{0: ParserFact, 1: ParserFact, 2: ParserFact}
     */
    private function wrapKey(array $wrap): array
    {
        return [$wrap['line'], $wrap['row'] ?? 0, $wrap['col'] ?? 0];
    }
}

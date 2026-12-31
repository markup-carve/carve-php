<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Table\TableParser;
use League\CommonMark\Extension\Table\TableStartParser;
use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\MarkdownParserStateInterface;

/**
 * league/commonmark's table start, with the table's rows checked against the inline budget as they are added.
 *
 * @internal
 */
final class TableBudgetStartParser implements BlockStartParserInterface
{
    private TableStartParser $tables;

    public function __construct(private InlineBudgetParser $budget, int $maxAutocompletedCells, private GfmExcessCells $excess)
    {
        $this->tables = new TableStartParser($maxAutocompletedCells);
    }

    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
    {
        // Four columns start an indented code block, even when its text looks like a table delimiter.
        if ($cursor->isIndented()) {
            return BlockStart::none();
        }
        $delimiter = $cursor->saveState();
        $start = $this->tables->tryStart($cursor, $parserState);
        $state = $start?->getCursorState();
        if ($start === null || $state === null) {
            return $start;
        }
        $cursor->restoreState($delimiter);
        // The library starts a table only where the header has as many cells as this row.
        $columns = count(TableParser::split($cursor->getRemainder()));
        $parsers = [];
        foreach ($start->getBlockParsers() as $parser) {
            $parsers[] = $parser instanceof TableParser
                ? new BudgetTableParser($parser, $this->budget, $this->excess, $columns)
                : $parser;
        }
        $cursor->restoreState($state);
        $budgeted = BlockStart::of(...$parsers)->at($cursor);

        return $start->isReplaceActiveBlockParser() ? $budgeted->replaceActiveBlockParser() : $budgeted;
    }
}

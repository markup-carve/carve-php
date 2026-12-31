<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\Table\TableParser;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Block\BlockContinue;
use League\CommonMark\Parser\Block\BlockContinueParserInterface;
use League\CommonMark\Parser\Block\BlockContinueParserWithInlinesInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\InlineParserEngineInterface;

/**
 * A league/commonmark table parser that refuses a row past the inline budget before keeping it.
 *
 * @internal
 */
final class BudgetTableParser implements BlockContinueParserWithInlinesInterface
{
    /**
     * The line being read, past the markers of its containers.
     */
    private ?Cursor $line = null;

    /**
     * The lines the table holds below its header, the delimiter row included.
     */
    private int $lines = 0;

    /**
     * @var array<int, int> Line below the header => the bytes in front of its row, where the row has excess cells.
     */
    private array $excessRows = [];

    public function __construct(
        private TableParser $table,
        private InlineBudgetParser $budget,
        private GfmExcessCells $excess,
        private int $columns,
    ) {
    }

    public function getBlock(): AbstractBlock
    {
        return $this->table->getBlock();
    }

    public function isContainer(): bool
    {
        return $this->table->isContainer();
    }

    public function canHaveLazyContinuationLines(): bool
    {
        return $this->table->canHaveLazyContinuationLines();
    }

    public function canContain(AbstractBlock $childBlock): bool
    {
        return $this->table->canContain($childBlock);
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue
    {
        $this->line = $cursor;

        return $this->table->tryContinue($cursor, $activeBlockParser);
    }

    public function addLine(string $line): void
    {
        $this->budget->checkLine($line);
        $this->table->addLine($line);
        $this->lines++;
        if ($this->line !== null && $this->excess->exceeds($line, $this->columns)) {
            $this->excessRows[$this->lines] = strlen($this->line->getLine()) - strlen(ltrim($line, " \t"));
        }
    }

    public function closeBlock(): void
    {
        $this->table->closeBlock();
        if ($this->excessRows === []) {
            return;
        }
        // Its start line can be that of a link definition above the header, but its last line is always a row.
        $header = (int)$this->getBlock()->getEndLine() - $this->lines - (int)$this->endsWithDirective();
        foreach ($this->excessRows as $below => $prefix) {
            $this->excess->add($header + $below, $below, $this->columns, $prefix);
        }
    }

    private function endsWithDirective(): bool
    {
        $node = $this->getBlock()->parent();
        while ($node instanceof Node) {
            if ($node instanceof Directive && $node->closed) {
                return true;
            }
            $node = $node->parent();
        }

        return false;
    }

    public function parseInlines(InlineParserEngineInterface $inlineParser): void
    {
        $this->table->parseInlines(new TrailingFormFeeds(true, $inlineParser));
    }
}

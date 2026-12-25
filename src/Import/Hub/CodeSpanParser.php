<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Parser\Inline\BacktickParser;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use WeakReference;

/**
 * CommonMark 6.1 code spans. The library forgets the last closer of a length once an earlier run of it is scanned
 * again, so a span after an unmatched run was text. The line endings a span consumed are kept for `GfmAssessments`,
 * which counts them for the source line of what follows (carve#7059).
 *
 * @internal
 */
final class CodeSpanParser implements InlineParserInterface
{
    /**
     * @var \WeakReference<\League\CommonMark\Parser\Cursor>|null
     */
    private ?WeakReference $cursor = null;

    private ?TickRuns $runs = null;

    public function __construct(private readonly ?GfmAssessments $assessments)
    {
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return (new BacktickParser())->getMatchDefinition();
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        $line = $cursor->getLine();
        $start = $cursor->getBytePosition();
        $length = strspn($line, '`', $start);
        $close = $this->runs($cursor)->closer($start + $length, $length);
        if ($close === null) {
            $cursor->advanceBy($length);
            $context->getContainer()->appendChild(new Text(str_repeat('`', $length)));

            return true;
        }
        $source = substr($line, $start + $length, $close - $start - $length);
        $cursor->advanceBy(2 * $length + mb_strlen($source, 'UTF-8'));
        $code = new Code(TickRuns::content($source));
        $context->getContainer()->appendChild($code);
        $lines = substr_count($source, "\n");
        if ($lines > 0 && $this->assessments !== null) {
            $this->assessments->consumed[$code] = $lines;
        }

        return true;
    }

    private function runs(Cursor $cursor): TickRuns
    {
        if ($this->runs === null || $this->cursor?->get() !== $cursor) {
            $this->cursor = WeakReference::create($cursor);
            $this->runs = new TickRuns($cursor->getLine());
        }

        return $this->runs;
    }
}

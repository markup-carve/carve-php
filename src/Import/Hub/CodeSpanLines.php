<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Parser\Inline\BacktickParser;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * The library's code span parser, keeping the line endings the span consumed, which its literal turns into spaces:
 * `GfmAssessments` counts them for the source line of what follows (carve#7059).
 *
 * @internal
 */
final class CodeSpanLines implements InlineParserInterface
{
    private BacktickParser $inner;

    public function __construct(private GfmAssessments $assessments)
    {
        $this->inner = new BacktickParser();
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        // The library's own match: older releases read the backtick run from it.
        return $this->inner->getMatchDefinition();
    }

    public function parse(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        $start = $cursor->getBytePosition();
        if (!$this->inner->parse($context)) {
            return false;
        }
        $lines = substr_count($cursor->getLine(), "\n", $start, $cursor->getBytePosition() - $start);
        $code = $context->getContainer()->lastChild();
        if ($lines > 0 && $code instanceof Code) {
            $this->assessments->consumed[$code] = $lines;
        }

        return true;
    }
}

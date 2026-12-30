<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The one walk of `hasRoundRisk()` skips every list without a paired inline, an image or a comment. It must answer as
 * the two full walks do, for the document and for each node in it.
 */
final class RoundRiskWalkTest extends TestCase
{
    #[DataProvider('sources')]
    public function testOneWalkAnswersAsTheTwoFullWalks(string $source, bool $risk): void
    {
        $document = Carve::parse($source);
        $read = new NodeRead();
        $pending = [$document];
        while (($node = array_pop($pending)) !== null) {
            $full = $this->ask('nodeHasRoundRisk', $node, false, false) || $this->ask('textHoldsOuterMark', $node, '');
            $this->assertSame($full, $this->ask('hasRoundRisk', $node), $node::class);
            foreach ($read->heldLists($node) as $nodes) {
                array_push($pending, ...array_values($nodes));
            }
        }
        $this->assertSame($risk, $this->ask('hasRoundRisk', $document));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function sources(): array
    {
        return [
            'plain text' => ["a b\n\n- c\n- d\n", false],
            'one span' => ["a *b* c\n", false],
            'two spans beside an opener' => ["*a* /b/ \\[c\n", true],
            'a mark in its own span' => ["*a \\* b*\n", true],
            'a mark in a link in the span' => ["*a [b \\* c](u) d*\n", false],
            'a brace before a span' => ["a \\{*b*\n", true],
            'a table cell' => ["|= a | b |\n| *c \\* d* | e |\n", true],
            'a table without risk' => ["|= a | b |\n| *c* | `d` |\n", false],
            'a caption' => ["![a](b)\n^ *c \\* d*\n", true],
            'a list item behind a safe block' => ["a\n\n- b\n- *c \\* d*\n", true],
            'a footnote' => ["a[^n]\n\n[^n]: *b \\* c*\n", true],
            'a comment' => ["a\n\n%% b\n\nc\n", false],
        ];
    }

    public function testCommentsInNestedQuotesAreWalkedOnce(): void
    {
        $source = str_repeat('> ', 160) . "a\n";
        for ($depth = 160; $depth > 0; $depth--) {
            $blank = rtrim(str_repeat('> ', $depth));
            $source .= $blank . "\n" . str_repeat('> ', $depth) . "%% c\n" . $blank . "\n";
        }
        $document = Carve::parse($source);

        // One full walk of the same tree is the measure. Revisited subtrees make the merged walk about 50 times slower.
        $full = $this->fastest(fn (): bool => $this->ask('nodeHasRoundRisk', $document, false, false));
        $this->assertLessThan(10 * $full, $this->fastest(fn (): bool => $this->ask('hasRoundRisk', $document)));
    }

    /**
     * @param \Closure(): bool $run
     */
    private function fastest(Closure $run): int
    {
        $best = PHP_INT_MAX;
        for ($try = 0; $try < 7; $try++) {
            $start = hrtime(true);
            $run();
            $best = min($best, hrtime(true) - $start);
        }

        return $best;
    }

    private function ask(string $method, Node $node, string|bool ...$context): bool
    {
        // A fresh session, so no answer comes from the memory of another call.
        return (new ReflectionMethod(WriteSession::class, $method))->invoke(new WriteSession(), $node, ...$context) === true;
    }
}

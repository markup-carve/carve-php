<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The checks of the writer's own output (C2-W-146) run only where they can change it, and the output stays the same.
 */
final class LintChecksOfSettledGroupsTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int}>
     */
    public static function openers(): iterable
    {
        yield 'below the depth cap' => [198, 3];
        yield 'the bracket takes the last level' => [199, 0];
        yield 'the bracket is behind the last level' => [200, 0];
        yield 'above the depth cap' => [201, 3];
    }

    #[DataProvider('openers')]
    public function testEscapesOfAGroupStayOnlyWhereTheyReadBack(int $openers, int $escapes): void
    {
        $words = trim(str_repeat('word word word word. ', 450));
        $source = "- $words\n\n  " . trim(str_repeat('*a ', $openers)) . " :n[[] x\n\n  _word_ end *b\n";
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame([], $written->diagnostics);
        self::assertSame($escapes, substr_count($written->source, '\\'));
        self::assertSame($source, str_replace('\\', '', $written->source));
    }

    public function testAnImportReadsNoWholeDocumentItsGroupsAlreadyChecked(): void
    {
        $words = str_repeat('word ', 2000) . 'end';
        $html = "<p>$words</p><p>caret ^[x] and *y</p>";
        $tree = Carve::importDocument($html)->tree;
        $session = new WriteSession(new TextWriteContext(importing: true));
        $written = $session->writeWithDiagnostics($tree, readsSupplied: false);

        self::assertSame("$words\n\ncaret ^\\[x] and \\*y\n", $written->source);
        self::assertSame([], $written->diagnostics);
        self::assertSame(7, $session->compare->positionedReads);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function sourcesWithoutACaretPair(): iterable
    {
        yield 'across code examples' => ["```\n^[a]\n```\n\n```\n\\[^b]\n```\n", 0];
        yield 'the marker of a definition' => ["x[^4]y[^5]\n\n[^4]: a ^\\[b] c\n\n[^5]: d\n", 4];
    }

    #[DataProvider('sourcesWithoutACaretPair')]
    public function testNoteCaretsWithoutAPairInTheirBlockCostNoRead(string $source, int $reads): void
    {
        $session = new WriteSession(new TextWriteContext());

        self::assertSame($source, $session->format($source));
        self::assertSame($reads, $session->compare->positionedReads);
    }
}

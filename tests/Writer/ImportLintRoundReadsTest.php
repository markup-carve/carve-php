<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The lint round of C2-W-146 over an imported tree reads and repairs again only what the write has not settled.
 */
final class ImportLintRoundReadsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int, int}>
     */
    public static function trees(): iterable
    {
        yield 'quotes only' => ['<p>The "Library" reads <code>&lt;stdin&gt;</code></p>', "The \\\"Library\\\" reads `<stdin>`\n", 0, 0];
        yield 'an unchanged group' => ['<p>{#d}\\</p>', "{#d}\\\\\n", 3, 1];
        yield 'a group whose span count reads back as a mark' => [
            '<ul><li>{#d} [](y)<table><tr><th colspan="2">{#d} [](y)</th></tr><tr><td>x</td><td>y</td></tr></table></li></ul>',
            "- {#d} \\[](y)\n\n  |= {#d} \\[](y) |= < |\n  | x | y |\n",
            4,
            1,
        ];
    }

    /**
     * The steps of the first write read the state a pass leaves, so only the round may take a kept pass.
     */
    public function testFirstWriteRunsItsPasses(): void
    {
        $html = '<table><tr><th>`&lt;r&gt;</th></tr></table><p>&gt;</p>';
        $session = new WriteSession(new TextWriteContext(importing: true));
        $written = $session->writeWithDiagnostics(Carve::importDocument($html)->tree, readsSupplied: false);
        self::assertSame("|= `\\<r> |\n\n\\>\n", $written->source);
        self::assertSame(3, $session->groupPassesRun);
    }

    #[DataProvider('trees')]
    public function testReads(string $html, string $source, int $reads, int $passes): void
    {
        $tree = Carve::importDocument($html)->tree;
        $session = new WriteSession(new TextWriteContext(importing: true));
        $written = $session->writeWithDiagnostics($tree, readsSupplied: false);
        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
        self::assertSame($reads, $session->compare->positionedReads);
        self::assertSame($passes, $session->groupPassesRun);
    }
}

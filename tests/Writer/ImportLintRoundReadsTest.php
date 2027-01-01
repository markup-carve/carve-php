<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteResult;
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
        yield 'attributes only' => [
            '<h1 class="t">A, b!</h1><p>See <a class="c" href="u.html">it</a>.</p>',
            "{.t}\n= A, b!\n\nSee [it](u.html){.c}.\n",
            0,
            0,
        ];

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

    /**
     * Only the heading without an escape and the bold text before a link take a pass. The others hold a typed quote, a
     * backslash in code or an attribute on a cell, which no pass changes.
     */
    public function testPassesOnlyTheOpenGroups(): void
    {
        $settled = '<p>It\'s "typed"</p><ul><li><code>A\B</code> "x"</li></ul><pre><code>a\b</code></pre>'
            . '<table><tr><th style="width:9px">H</th></tr><tr><td>"c" <code>\d</code></td></tr></table>';
        $session = $this->imported('<h2>A</h2>' . str_repeat($settled, 4) . '<p><b>a</b>: <a href="u">x</a></p>', $written);

        self::assertStringStartsWith("== A\n\nIt\\'s \\\"typed\\\"\n\n- `A\\B` \\\"x\\\"\n\n```\na\\b\n```\n\n", $written->source);
        self::assertSame(2, $session->groupPassesRun);
    }

    public function testReadsManyHeadingsWithAnEscapeOnce(): void
    {
        $html = '';
        for ($at = 0; $at < 20; $at++) {
            $html .= '<h2>"q" ' . $at . '</h2><p>x</p>';
        }
        $session = $this->imported($html . '<p><b>a</b>: <a href="u">x</a></p>', $written);

        self::assertSame(1, $session->compare->positionedReads);
        self::assertSame(1, $session->groupPassesRun);
    }

    /**
     * @param-out \MarkupCarve\Carve\Writer\WriteResult $written
     */
    private function imported(string $html, ?WriteResult &$written): WriteSession
    {
        $session = new WriteSession(new TextWriteContext(importing: true));
        $written = $session->writeWithDiagnostics(Carve::importDocument($html)->tree, readsSupplied: false);

        return $session;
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

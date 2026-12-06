<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve#7172: a GFM note and every reference to it take the first definition's label as written. Cases from
// carve-js main import/test/gfm-note-label-case-7172.test.ts; bytes match carve-js main.
final class GfmNoteLabelCase7172Test extends TestCase
{
    /**
     * @return array<array{string, string}>
     */
    public static function labelProvider(): array
    {
        return [
            ["Text[^Note].\n\n[^Note]: Body.\n", "Text[^Note].\n\n[^Note]: Body.\n"],
            ["Text[^NOTE] and [^note].\n\n[^Note]: Body.\n", "Text[^Note] and [^Note].\n\n[^Note]: Body.\n"],
            ["Text[^Ärger] [^ärger].\n\n[^ÄRGER]: Body.\n", "Text[^ÄRGER] [^ÄRGER].\n\n[^ÄRGER]: Body.\n"],
            ["Text[^ẞ] [^ss].\n\n[^ß]: Body.\n", "Text[^ß] [^ß].\n\n[^ß]: Body.\n"],
            ["Text[^MiXeD-Ab].\n\n[^mixed-ab]: Body.\n", "Text[^mixed-ab].\n\n[^mixed-ab]: Body.\n"],
            ["- a[^X]\n\n> b[^x]\n\n[^X]: Body[^Y].\n\n[^Y]: Two.\n", "- a[^X]\n\n> b[^X]\n\n[^X]: Body[^Y].\n\n[^Y]: Two.\n"],
            ["A[^Note].\n\n[^Note]: First.\n\n[^NOTE]: Second.\n", "A[^Note].\n\n[^Note]: First.\n"],
            ["Only.\n\n[^Unused]: Body.\n", "Only.\n\n[^Unused]: Body.\n"],
            ["[^X]: note\n", "[^X]: note\n"],
        ];
    }

    #[DataProvider('labelProvider')]
    public function testLabelAsWritten(string $markdown, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source);
    }

    public function testEveryReferenceStaysLinked(): void
    {
        $source = Carve::importDocument("Text[^NOTE] and [^note].\n\n[^Note]: Body.\n", ...Opts::import(['from' => 'gfm']))->source;

        $this->assertSame(2, substr_count(Carve::render($source), 'role="doc-noteref"'));
    }
}

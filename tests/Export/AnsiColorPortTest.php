<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Output\WriterRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The colorless ANSI route restored by carve-php#6238.
 */
final class AnsiColorPortTest extends TestCase
{
    public function testAnsiCanKeepLayoutWithoutColor(): void
    {
        // 0.1 tests: NonHtmlCrossRefTest::testHeadingRefResolves and ::testForwardHeadingRefResolves (ansi row).
        $tree = Carve::parse("= Title\n\nSee </#Title>.");
        $expected = "Title\n═════\n\nSee Title.\n";
        self::assertSame($expected, (new AnsiExporter(useColors: false))->export($tree)->output);
        self::assertSame($expected, Carve::writeTo('ansi', $tree, null, new WriterRegistry([new AnsiExporter(useColors: false)])));
        self::assertStringContainsString("\e[", Carve::writeTo('ansi', $tree));
    }

    public function testCliNoColorWritesTheSameLayout(): void
    {
        $in = fopen('php://temp', 'w+');
        $out = fopen('php://temp', 'w+');
        $err = fopen('php://temp', 'w+');
        fwrite($in, "= Title\n\nSee </#Title>.\n");
        rewind($in);
        self::assertSame(0, Command::main(['render', '--to', 'ansi', '--no-color', '-'], $in, $out, $err));
        rewind($out);
        self::assertSame("Title\n═════\n\nSee Title.\n", stream_get_contents($out));
    }

    public function testAnOuterStyleGoesOnBehindAnInnerOne(): void
    {
        $ansi = static fn (string $source): string => str_replace("\e[", '<', Carve::writeTo('ansi', Carve::parse($source)));

        self::assertSame("<1mDo <3mnot<0m<1m delete<0m x\n", $ansi('*Do /not/ delete* x'));
        self::assertSame("<3ma <1mb <4mc<0m<3m d<0m\n", $ansi('/a *b {_c_}* d/'));
    }

    public function testPlainTextKeepsTheIndentationOfTheFirstCodeLine(): void
    {
        $plain = static fn (string $source): string => Carve::writeTo('plain', Carve::parse($source));

        self::assertSame("\"    a\n  b\"\n", $plain("> ```\n>     a\n>   b\n> ```"));
        self::assertSame("-     a\n  b\n", $plain("- ```\n      a\n    b\n  ```"));
    }
}

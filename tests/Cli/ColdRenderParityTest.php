<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ColdRenderParityTest extends TestCase
{
    /**
     * Default source renders, including the two syntax shapes kept on the typed path.
     *
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'empty source' => ['', "\n"],
            'literal paragraph' => ["x x \n", "<p>x x</p>\n"],
            'simple table' => [
                "|= A |= B |\n| a | b |\n",
                "<table>\n  <thead>\n    <tr><th scope=\"col\">A</th><th scope=\"col\">B</th></tr>\n"
                    . "  </thead>\n  <tbody>\n    <tr><td>a</td><td>b</td></tr>\n  </tbody>\n</table>\n",
            ],
            'empty anonymous div' => ["::::\n", "<div>\n\n</div>\n"],
            'code spans' => ["`a``b` `` x ` y ``\n", "<p><code>a``b</code> <code> x ` y </code></p>\n"],
            'plus continuation' => [
                " | a | b ^[fn]|\n+ c | d | \n",
                "<table>\n  <tbody>\n"
                    . "    <tr><td>a c</td><td>b <a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a> d</td></tr>\n"
                    . "  </tbody>\n</table>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n  <hr>\n  <ol>\n    "
                    . "<li id=\"fn1\">\n"
                    . "      <p>fn<a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n  </ol>\n</section>\n",
            ],
            'compact plus continuation with inline footnote' => [
                "| a^[n] | b |\n+c | d |\n",
                "<table>\n  <tbody>\n"
                    . "    <tr><td>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a> c</td><td>b d</td></tr>\n"
                    . "  </tbody>\n</table>\n"
                    . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n  <hr>\n  <ol>\n    "
                    . "<li id=\"fn1\">\n"
                    . "      <p>n<a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                    . "    </li>\n  </ol>\n</section>\n",
            ],
            'unclosed fence' => ["```\n", "<pre><code></code></pre>\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testDefaultSourceRender(string $source, string $expected): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $source);
        rewind($in);
        self::assertSame(0, Command::main(['-'], $in, $out, $err));
        rewind($out);
        rewind($err);
        self::assertSame($expected, stream_get_contents($out));
        self::assertSame('', stream_get_contents($err));
    }

    public function testExplicitIncludesOptionIsValidated(): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "x x\n");
        rewind($in);
        self::assertSame(2, Command::main(['render', '--option', 'includes=42', '-'], $in, $out, $err));
        rewind($out);
        rewind($err);
        self::assertSame('', stream_get_contents($out));
        self::assertSame("carve[usage]: option includes: invalid resolver\n", stream_get_contents($err));
    }

    public function testStrictEmptyDivKeepsTheParseDiagnostic(): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, ":::\n");
        rewind($in);
        self::assertSame(1, Command::main(['--strict', '-'], $in, $out, $err));
        rewind($out);
        rewind($err);
        self::assertSame("<div>\n\n</div>\n", stream_get_contents($out));
        self::assertSame('', stream_get_contents($err));
    }

    public function testResolvedIncludeKeepsContinuationFootnoteOutput(): void
    {
        $main = tmpfile();
        $child = tmpfile();
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($main);
        self::assertIsResource($child);
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        $mainPath = stream_get_meta_data($main)['uri'];
        $childPath = stream_get_meta_data($child)['uri'];
        self::assertIsString($mainPath);
        self::assertIsString($childPath);
        fwrite($child, "| a^[n] | b |\n+c | d |\n");
        fwrite($main, "head\n\n{{ " . basename($childPath) . " }}\n");
        self::assertSame(0, Command::main(['render', $mainPath], $in, $out, $err));
        rewind($out);
        self::assertSame(
            "<p>head</p>\n<table>\n  <tbody>\n"
                . "    <tr><td>a<a id=\"fnref1\" href=\"#fn1\" role=\"doc-noteref\"><sup>1</sup></a> c</td><td>b d</td></tr>\n"
                . "  </tbody>\n</table>\n"
                . "<section role=\"doc-endnotes\" aria-label=\"Footnotes\">\n  <hr>\n  <ol>\n    "
                . "<li id=\"fn1\">\n"
                . "      <p>n<a href=\"#fnref1\" role=\"doc-backlink\" aria-label=\"Back to reference\">↩</a></p>\n"
                . "    </li>\n  </ol>\n</section>\n",
            stream_get_contents($out),
        );
    }
}

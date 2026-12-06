<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class GfmControlUrl7212Test extends TestCase
{
    public function testRuledPointyAutolink(): void
    {
        $source = Carve::importDocument("<http://\x07>", ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame("<[http://\x07>](http://%07>)\n", $source);
        self::assertStringContainsString('href="http://%07&gt;"', Carve::render($source));
    }

    public function testControlSchemesTailsAndContexts(): void
    {
        $contexts = [
            static fn (string $url): string => '<' . $url,
            static fn (string $url): string => $url,
            static fn (string $url): string => '> <' . $url,
            static fn (string $url): string => '- <' . $url,
            static fn (string $url): string => 'before <' . $url . ' after',
        ];
        $checked = 0;
        foreach ([1, 2, 3, 7, 8, 14, 31] as $code) {
            foreach (['http', 'https', 'HTTP', 'HTTPS'] as $scheme) {
                foreach (['>', '>x', '>tail', '>1'] as $tail) {
                    foreach ($contexts as $context) {
                        $url = $scheme . '://' . chr($code) . $tail;
                        $encoded = $scheme . '://%' . strtoupper(str_pad(dechex($code), 2, '0', STR_PAD_LEFT)) . $tail;
                        $source = Carve::importDocument($context($url), ...Opts::import(['from' => 'gfm']))->source;
                        self::assertStringContainsString('[' . $url . '](' . $encoded . ')', $source);
                        $checked++;
                    }
                }
            }
        }
        self::assertSame(560, $checked);
    }

    public function testAdjacentAndNestedForms(): void
    {
        $url = "http://\x07>";
        $linked = '[' . $url . '](http://%07>)';
        self::assertSame("`<{$url}`\n", Carve::importDocument("`<{$url}`", ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame("/<{$linked}/\n", Carve::importDocument("*<{$url}*", ...Opts::import(['from' => 'gfm']))->source);
        self::assertStringContainsString($linked, Carve::importDocument("> - <{$url}", ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame(
            "before <{$linked} after\n",
            Carve::importDocument("before <{$url} after", ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame(
            "[http://a\x07b](http://a%07b)\n",
            Carve::importDocument("http://a\x07b", ...Opts::import(['from' => 'gfm']))->source,
        );
    }

    public function testLinkLabelTailAndHostRules(): void
    {
        self::assertSame("[http://\x07](x)\n", Carve::importDocument("[http://\x07](x)", ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame("![http://\x07](x)\n", Carve::importDocument("![http://\x07](x)", ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame(
            "[http://\x07](http://%07)©\n",
            Carve::importDocument("http://\x07&copy;", ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame(
            "[http://\x07](http://%07)&x;\n",
            Carve::importDocument("http://\x07&x;", ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame(
            "[http://\x07&foo1](http://%07&foo1);\n",
            Carve::importDocument("http://\x07&foo1;", ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame("http://\x07_foo\n", Carve::importDocument("http://\x07_foo", ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame("http://\x07_a.b\n", Carve::importDocument("http://\x07_a.b", ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame(
            "[http://\x07_a.b.c/x](http://%07_a.b.c/x)\n",
            Carve::importDocument("http://\x07_a.b.c/x", ...Opts::import(['from' => 'gfm']))->source,
        );
        self::assertSame("<http://\x7f>\n", Carve::importDocument("<http://\x7f>", ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame(
            "[http://\x07\u{00a0}end](http://%07%C2%A0end)\n",
            Carve::importDocument("http://\x07\u{00a0}end", ...Opts::import(['from' => 'gfm']))->source,
        );
    }

    public function testTableColumnShiftAndSiblingBlocks(): void
    {
        $url = "http://\x07>";
        $linked = '<[' . $url . '](http://%07>)';
        $cases = [
            "| URL |\n| --- |\n| <{$url} |" => "|= URL |\n| {$linked} |\n",
            "| left | right |\n| --- | --- |\n| x | <{$url} |" => "|= left |= right |\n| x | {$linked} |\n",
            "| left | right |\n| --- | --- |\n| <{$url} | x |" => "|= left |= right |\n| {$linked} | x |\n",
            "> - before <{$url} after" => "> - before {$linked} after\n",
            "a\n\n- <{$url}\n\nb" => "a\n\n- {$linked}\n\nb\n",
        ];
        foreach ($cases as $input => $expected) {
            self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
        }
    }
}

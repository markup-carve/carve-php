<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// C2-H-185: a `data-carve-ref` whose key no label can hold is ignored (carve#7492).
final class ReferenceKeys7492Test extends TestCase
{
    /**
     * @var string
     */
    private const IGNORED = 'import-carrier-ignored';

    /**
     * @return array<string, array{string, string, int}> The HTML, its source and the number of ignored carriers.
     */
    public static function htmlProvider(): array
    {
        $cases = [];
        foreach (['a %% b', 'a]b', 'a[b', 'a\\\\[b', '[x]'] as $key) {
            $cases['link ' . $key] = ['<p><a href="/o" data-carve-ref="' . $key . '">t</a></p>', "[t](/o)\n", 1];
            $cases['image ' . $key] = ['<p><img src="/o" alt="t" data-carve-ref="' . $key . '"></p>', "![t](/o)\n", 1];
        }
        foreach (['a%%b', 'a\\[b\\]', 'a|b'] as $key) {
            $cases['kept ' . $key] = ['<p><a href="/o" data-carve-ref="' . $key . '">t</a></p>', "[t][{$key}]\n\n[{$key}]: /o\n", 0];
        }
        $heading = '<h1 id="a-b">a[b</h1>';
        $bracketed = '<h1 id="A-b">A [b]</h1>';
        $collapsed = ' data-carve-ref="A [b]" data-carve-ref-collapsed>';
        $link = '<a href="/o" data-carve-ref="a[b">x</a>';
        $piped = '<a href="/o" data-carve-ref="a\\|b">t</a>';
        $image = '<p>x <img src="/o" alt="a %% b" data-carve-ref="a %% b" data-carve-ref-';

        return $cases + [
            'kept @x' => ['<p><a href="/o" data-carve-ref="@x">t</a></p>', "[t][ @x]\n\n[@x]: /o\n", 0],
            'a heading gives the key' => [
                $heading . '<p><a href="#a-b" data-carve-ref="a[b">t</a></p>', "{#a-b}\n= a[b\n\n[t][a[b]\n", 0,
            ],
            'another destination than the heading' => [
                $heading . '<p><a href="#z" data-carve-ref="a[b">t</a></p>', "{#a-b}\n= a[b\n\n[t](#z)\n", 1,
            ],
            'the text spells the key' => [
                $bracketed . '<p><a href="#A-b"' . $collapsed . 'A [b]</a></p>', "{#A-b}\n= A [b]\n\n[A [b]][]\n", 0,
            ],
            'the text does not spell the key' => [
                $bracketed . '<p><a href="#A-b"' . $collapsed . 'x</a></p>', "{#A-b}\n= A [b]\n\n[x](#A-b)\n", 1,
            ],
            'a collapsed reference without a destination' => [
                '<h1 id="h">a[b]c</h1><p>x <a data-carve-ref="a[b]c" data-carve-ref-collapsed>y</a></p>', "{#h}\n= a[b]c\n\nx y\n", 1,
            ],
            'an escaped pipe in a cell' => ["<table><tr><td>{$piped}</td></tr></table>", "| [t](/o) |\n", 1],
            'an escaped pipe in a paragraph' => ["<p>{$piped}</p>", "[t][a\\|b]\n\n[a\\|b]: /o\n", 0],
            'a second element without a destination' => [
                "<p>{$link} <a data-carve-ref=\"a[b\">y</a> z</p>", "[x](/o) y z\n", 2,
            ],
            'its title' => ["<p>{$link} <a title=\"T\" data-carve-ref=\"a[b\">y</a></p>", "[x](/o) [y]{title=T}\n", 2],
            'a denied image in a link without a destination' => [
                "<p>{$link} <a data-carve-ref=\"a[b\"><b>y <img src=\"javascript:x\" alt=\"q\" data-carve-ref=\"a[b\"></b></a></p>",
                "[x](/o) *y q*\n",
                3,
            ],
            'a denied image alone in a paragraph' => [
                "<p>{$link}</p><p><img src=\"javascript:x\" alt=\"q\" data-carve-ref=\"a[b\" data-carve-ref-shortcut></p>",
                "[x](/o)\n\nq\n",
                2,
            ],
            'a denied collapsed image alone in a paragraph' => [
                '<p><img src="javascript:x" alt="q" data-carve-ref="a]b" data-carve-ref-collapsed></p>', "q\n", 1,
            ],
            'a denied image in a figure' => [
                "<p>{$link}</p><figure><img src=\"javascript:x\" alt=\"q\" data-carve-ref=\"a[b\"><figcaption>c</figcaption></figure>",
                "[x](/o)\n\n::: figure\nq\n:::\n^ c\n",
                2,
            ],
            'a shortcut image alone in a paragraph' => [
                '<p><img src="/o" alt="q" data-carve-ref="a[b" data-carve-ref-shortcut></p>', "![q](/o)\n", 1,
            ],
            'a collapsed image whose alt text is the key' => [$image . 'collapsed></p>', "x ![a %% b][]\n\n[a %% b]: /o\n", 0],
            'a shortcut image whose alt text is the key' => [$image . 'shortcut></p>', "x ![a %% b]\n\n[a %% b]: /o\n", 0],
            'the title, attributes and destination of each element' => [
                '<p><a href="/o" title="T" class="c" data-carve-ref="a[b" data-carve-ref-collapsed>t</a> '
                    . '<a href="/p" data-carve-ref="a[b" data-carve-ref-shortcut>u</a></p>',
                "[t](/o \"T\"){.c} [u](/p)\n",
                2,
            ],
            'one report for an element split in a stanza' => [
                '<div class="line-block" data-carve-line-block><p>x <a href="/o" data-carve-ref="a[b">t<br>u</a></p></div>',
                "::: |\nx [t](/o)\n[u](/o)\n:::\n",
                1,
            ],
        ];
    }

    #[DataProvider('htmlProvider')]
    public function testReadsTheCarrierOnlyWhereALabelHoldsItsKey(string $html, string $source, int $ignored): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));
        $codes = array_column($result->diagnostics, 'code');
        $this->assertSame($source, $result->source);
        $this->assertCount($ignored, array_keys($codes, self::IGNORED, true));
        $this->assertNotContains('structure-unspellable', $codes);
    }

    public function testKeepsWhatADeniedImageWithoutACarrierKeeps(): void
    {
        $image = '<img src="javascript:x" alt="q" title="T" longdesc="/d"';
        $carried = '<p><a href="/o" data-carve-ref="a[b">x</a> ' . $image . ' data-carve-ref="a[b"></p>';
        $this->assertSame(
            Carve::importDocument('<p><a href="/o">x</a> ' . $image . '></p>', ...Opts::import(['from' => 'html']))->source,
            Carve::importDocument($carried, ...Opts::import(['from' => 'html']))->source,
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function djotProvider(): array
    {
        return [
            'a full reference' => ['[t][a %% b]', "\\[t]\\[a \\%% b]\n"],
            'a full image' => ['![t][a %% b]', "!\\[t]\\[a \\%% b]\n"],
            'a collapsed reference' => ['[a %% b][] x', "\\[a \\%% b]\\[] x\n"],
            'a collapsed image' => ['![a %% b][] x', "![a %% b][] x\n"],
        ];
    }

    #[DataProvider('djotProvider')]
    public function testKeepsAnUnresolvedDjotReferenceAsText(string $input, string $source): void
    {
        $this->assertSame($source, Carve::importDocument($input . "\n", ...Opts::import(['from' => 'djot']))->source);
    }
}

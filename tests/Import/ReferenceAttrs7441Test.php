<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The definition attributes carrier `data-carve-ref-attrs` (carve#7441, C2-H-224, C2-H-225).
 */
final class ReferenceAttrs7441Test extends TestCase
{
    public function testReferenceNamesTheAttributesOfItsDefinitionUnderRoundtrip(): void
    {
        $this->assertSame(
            '<p><a href="/u" data-carve-ref="a" data-carve-ref-shortcut data-carve-ref-attrs="{.c k=1}" class="c" k="1">a</a> and '
            . '<a href="/u" data-carve-ref="a" data-carve-ref-attrs="{.c k=1}" id="i" class="c" k="2">b</a></p>',
            Carve::render("[a] and [b][a]{#i k=2}\n\n{.c k=1}\n[a]: /u", ...Opts::render(['roundtrip' => true])),
        );
    }

    public function testNoCarrierWithoutRoundtripOrDefinitionAttributes(): void
    {
        $this->assertSame('<p><a href="/u" class="c">a</a></p>', Carve::render("[a]\n\n{.c}\n[a]: /u"));
        $this->assertSame(
            '<p><a href="/u" data-carve-ref="a" data-carve-ref-shortcut>a</a></p>',
            Carve::render("[a]\n\n[a]: /u", ...Opts::render(['roundtrip' => true])),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function roundTrips(): array
    {
        return [
            'shortcut with a titled definition' => ["[a]: /url\n  \"Title\"\n  {.c}\n\nSee [a].\n"],
            'own id, class and key' => ["[a] and [b][a]{#i .d k=2}\n\n{.c k=1}\n[a]: /u\n"],
            'images with languages' => ["![a] x ![b][a]{:fr}\n\n{#d .c :de k=\"v w\"}\n[a]: /i.png\n"],
            'collapsed' => ["[a][]\n\n{.c .d}\n[a]: /u\n"],
        ];
    }

    #[DataProvider('roundTrips')]
    public function testUnchangedRoundTripHtmlGivesBackTheSourceTree(string $input): void
    {
        $html = Carve::render($input, ...Opts::render(['roundtrip' => true]));
        $result = HtmlImporter::import($html);
        $this->assertSame([], $result->diagnostics);
        $this->assertSame($html, Carve::render($result->source, ...Opts::render(['roundtrip' => true])));
    }

    public function testShortcutWhoseDefinitionCarriesAClassKeepsItsForm(): void
    {
        $html = '<p>See <a href="/url" title="Title" data-carve-ref="a" data-carve-ref-shortcut '
            . 'data-carve-ref-attrs="{.c}" class="c">a</a>.</p>';
        $this->assertSame("See [a].\n\n{.c}\n[a]: /url \"Title\"\n", HtmlImporter::import($html)->source);
    }

    public function testAttributeThatMakesTheShortcutASpanLeavesAFullReference(): void
    {
        $result = HtmlImporter::import('<p>x <a href="/u" data-carve-ref="b" data-carve-ref-shortcut="" id="r">b</a></p>');
        $this->assertSame("x [b][b]{#r}\n\n[b]: /u\n", $result->source);
        $this->assertSame(['import-carrier-ignored'], self::codes($result->diagnostics));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function ignoredCarriers(): array
    {
        return [
            'no attribute block' => [
                '<p><a href="/u" data-carve-ref="b" data-carve-ref-attrs="{.c" class="c">x</a></p>',
                "[x][b]{.c}\n\n[b]: /u\n",
            ],
            'an empty block' => [
                '<p><a href="/u" data-carve-ref="b" data-carve-ref-attrs="{}" class="c">x</a></p>',
                "[x][b]{.c}\n\n[b]: /u\n",
            ],
            'classes not at the front' => [
                '<p><a href="/u" data-carve-ref="b" data-carve-ref-attrs="{.c}" class="d c">x</a></p>',
                "[x][b]{.d .c}\n\n[b]: /u\n",
            ],
            'no id where the value has one' => [
                '<p><a href="/u" data-carve-ref="b" data-carve-ref-attrs="{#d}">x</a></p>',
                "[x][b]\n\n[b]: /u\n",
            ],
            'no lang where the value has one' => [
                '<p><a href="/u" data-carve-ref="b" data-carve-ref-attrs="{:de}">x</a></p>',
                "[x][b]\n\n[b]: /u\n",
            ],
            'no reference key' => ['<p><a href="/u" data-carve-ref-attrs="{.c}" class="c">x</a></p>', "[x](/u){.c}\n"],
            'an autolink' => [
                '<p><a href="https://e.org" data-carve-autolink data-carve-ref-attrs="{.c}">https://e.org</a></p>',
                "<https://e.org>\n",
            ],
        ];
    }

    #[DataProvider('ignoredCarriers')]
    public function testCarrierIsIgnored(string $html, string $expected): void
    {
        $result = HtmlImporter::import($html);
        $this->assertSame($expected, $result->source);
        $this->assertSame(['import-carrier-ignored'], self::codes($result->diagnostics));
    }

    public function testLaterElementIsReadWithoutItsCarrier(): void
    {
        $this->assertSame("[x][b] [y][b]{.d}\n\n{.c}\n[b]: /u\n", HtmlImporter::import(
            '<p><a href="/u" data-carve-ref="b" data-carve-ref-attrs="{.c}" class="c">x</a> '
            . '<a href="/u" data-carve-ref="b" data-carve-ref-attrs="{.d}" class="d">y</a></p>',
        )->source);
        $this->assertSame("[x][b] [y][b]{.c}\n\n[b]: /u\n", HtmlImporter::import(
            '<p><a href="/u" data-carve-ref="b">x</a> <a href="/u" data-carve-ref="b" data-carve-ref-attrs="{.c}" class="c">y</a></p>',
        )->source);
    }

    public function testKeyTheElementDoesNotHoldIsNotGivenToTheDefinition(): void
    {
        $this->assertSame("[x][b]\n\n{m=2}\n[b]: /u\n", HtmlImporter::import(
            '<p><a href="/u" data-carve-ref="b" data-carve-ref-attrs="{k=1 m=2}" m="2">x</a></p>',
        )->source);
    }

    public function testKeyTheFirstElementDoesNotHoldStaysOnALaterElement(): void
    {
        $html = Carve::render("![a][r] [x][r]\n\n{alt=foo}\n[r]: /u", ...Opts::render(['roundtrip' => true]));
        $this->assertSame("![a][r] [x][r]{alt=foo}\n\n[r]: /u\n", HtmlImporter::import($html)->source);
    }

    public function testHeadingReferenceKeepsTheCarrierAttributes(): void
    {
        $html = Carve::render("[Intro][]\n\n{.c}\n[Intro]: #intro\n\n{#intro}\n# Intro", ...Opts::render(['roundtrip' => true]));
        $this->assertSame("[Intro][]{.c}\n\n{#intro}\n= Intro\n", HtmlImporter::import($html)->source);
    }

    public function testKeyNoLabelSpellsKeepsTheCarrierAttributesOnItsInlineLink(): void
    {
        $this->assertSame("[x](/u){.c}\n", HtmlImporter::import(
            '<p><a href="/u" data-carve-ref="a[b" data-carve-ref-attrs="{.c}" class="c">x</a></p>',
        )->source);
    }

    public function testCopiesOfAReferenceSplitAtLineEndsKeepTheCarrierAttributes(): void
    {
        $this->assertSame("::: |\n[x][intro]{.c}\n[y][intro]{.c}\n:::\n\n{#intro}\n= intro\n", HtmlImporter::import(
            '<div class="line-block" data-carve-line-block><p><a href="#intro" data-carve-ref="intro" '
            . 'data-carve-ref-attrs="{.c}" class="c">x<br>y</a></p></div>'
            . '<section data-carve-explicit-id id="intro"><h1>intro</h1></section>',
        )->source);
    }

    public function testAttributeTheReferenceAndItsDefinitionBothGiveComesBackOnTheDefinition(): void
    {
        $html = Carve::render("[x][r]{k=1}\n\n{k=1}\n[r]: /u", ...Opts::render(['roundtrip' => true]));
        $this->assertSame("[x][r]\n\n{k=1}\n[r]: /u\n", HtmlImporter::import($html)->source);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function codes(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code->value, $diagnostics);
    }
}

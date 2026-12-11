<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7300 (C2-M-043, C2-M-118): a figure around one figure group collapses into it, and a figure group inside
 * another one is the div source reads. Ports carve-js test/figure-nesting-7300.test.ts.
 */
final class FigureNesting7300Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function collapses(): array
    {
        $panel = self::panel('a.png', 'a');

        return [
            'H6' => ['<figure><figure><p>x</p></figure><figcaption>z</figcaption></figure>', "::: figure\nx\n:::\n^ z\n"],
            'H11' => ['<figure><figure><p>x</p><figcaption>y</figcaption></figure></figure>', "::: figure\nx\n:::\n^ y\n"],
            'H12' => [
                '<figure id="o"><figure class="g"><p>x</p><p>w</p></figure><figcaption>z</figcaption></figure>',
                "{#o .g}\n::: figure\nx\n\nw\n:::\n^ z\n",
            ],
            'H15' => [
                '<figure class="wide"><figure class="carve-figure-group">' . $panel . '<figcaption>G</figcaption></figure></figure>',
                "{.wide}\n::: figure\n![a](a.png)\n^ a\n:::\n^ G\n",
            ],
            'three wrappers' => [
                '<figure class="a"><figure class="b"><figure><p>x</p><figcaption>y</figcaption></figure></figure></figure>',
                "{.a .b}\n::: figure\nx\n:::\n^ y\n",
            ],
        ];
    }

    #[DataProvider('collapses')]
    public function testCollapse(string $html, string $source): void
    {
        self::assertSame([$source, []], self::imported($html));
    }

    public function testFigureIdReplacedByGroupIdIsReported(): void
    {
        self::assertSame(
            ["{#i}\n::: figure\nx\n:::\n", ['import-attribute-dropped']],
            self::imported('<figure id="o"><figure id="i"><p>x</p></figure></figure>'),
        );
    }

    public function testCaptionedGroupKeptInsideOuterGroupIsRepaired(): void
    {
        self::assertSame(
            [":::: figure\n{.figure}\n:::\nx\n\ny\n:::\n::::\n^ z\n", ['import-structure-repaired']],
            self::imported('<figure><figure><p>x</p><figcaption>y</figcaption></figure><figcaption>z</figcaption></figure>'),
        );
    }

    public function testH7CarveGroupNestedInItself(): void
    {
        $html = '<figure class="carve-figure-group"><figure class="carve-figure-group">' . self::panel('a.png', 'a')
            . '<figcaption>inner</figcaption></figure><figcaption>outer</figcaption></figure>';
        self::assertSame(
            [":::: figure\n{.figure}\n:::\n![a](a.png)\n^ a\n\ninner\n:::\n::::\n^ outer\n", ['import-structure-repaired']],
            self::imported($html),
        );
    }

    public function testH13WordPressGalleryWithLinkedFirstImage(): void
    {
        $html = '<figure class="wp-block-gallery"><figure class="wp-block-image"><a href="a.jpg"><img src="a.jpg" alt="a"></a></figure>'
            . '<figure class="wp-block-image"><img src="b.jpg" alt="b"><figcaption>B</figcaption></figure>'
            . '<figcaption>Gallery</figcaption></figure>';
        $source = "{.wp-block-gallery}\n:::: figure\n{.figure .wp-block-image}\n:::\n[![a](a.jpg)](a.jpg)\n:::\n\n"
            . "{.wp-block-image}\n![b](b.jpg)\n^ B\n::::\n^ Gallery\n";
        self::assertSame([$source, ['import-structure-repaired']], self::imported($html));
    }

    public function testGroupInsideQuoteOfGroup(): void
    {
        $html = '<figure class="carve-figure-group">' . self::panel('a.png', 'a')
            . '<blockquote><figure><p>x</p><figcaption>y</figcaption></figure></blockquote><figcaption>G</figcaption></figure>';
        self::assertSame(
            [":::: figure\n![a](a.png)\n^ a\n\n> {.figure}\n> :::\n> x\n>\n> y\n> :::\n::::\n^ G\n", ['import-structure-repaired']],
            self::imported($html),
        );
    }

    public function testRepairsReportedInSourceOrder(): void
    {
        $html = '<figure><figure><figure><p>a</p><figcaption>b</figcaption></figure><p>c</p></figure>'
            . '<figure><p>d</p><figcaption>e</figcaption></figure><figcaption>f</figcaption></figure>';
        $offsets = array_map(static fn ($d): int => $d->range?->startOffset, Carve::importDocument($html)->diagnostics);
        self::assertSame([8, 16, 84], $offsets);
    }

    public function testGroupsAtEveryDepthEachReportedOnce(): void
    {
        $html = '<figure><figure><p>x</p><figcaption>y</figcaption></figure><figure><figure><p>u</p><figcaption>v</figcaption></figure>'
            . '<p>w</p></figure><figcaption>z</figcaption></figure>';
        [$source, $codes] = self::imported($html);
        self::assertSame(array_fill(0, 3, 'import-structure-repaired'), $codes);
        self::assertSame(
            "::::: figure\n{.figure}\n:::\nx\n\ny\n:::\n\n{.figure}\n::::\n{.figure}\n:::\nu\n\nv\n:::\n\nw\n::::\n:::::\n^ z\n",
            $source,
        );
    }

    public function testDivKeepsIdClassesAfterFigureAndLang(): void
    {
        $html = '<figure class="carve-figure-group"><figure id="n" class="carve-figure-group k" lang="de">' . self::panel('a.png')
            . '<figcaption>in</figcaption></figure><p>p</p><figcaption>out</figcaption></figure>';
        $group = self::at(ImportTree::array(Carve::importDocument($html)), 'children', 0);
        self::assertSame('figure_group', self::at($group, 'type'));
        self::assertSame('div', self::at($group, 'children', 0, 'type'));
        self::assertSame(
            Corpus::sorted(['id' => 'n', 'classes' => ['figure', 'k']]),
            Corpus::sorted(self::at($group, 'children', 0, 'attrs')),
        );
        self::assertSame('de', self::at($group, 'children', 0, 'lang'));
        self::assertSame('paragraph', self::at($group, 'children', 1, 'type'));
    }

    public function testCollapsedGroupIsStillReportedWhenRepaired(): void
    {
        self::assertSame(
            [":::: figure\n{.figure}\n:::\nx\n:::\n::::\n", ['import-structure-repaired']],
            self::imported('<figure class="carve-figure-group"><figure><figure><p>x</p></figure></figure></figure>'),
        );
    }

    public function testGroupInsideNoGroupIsUnchanged(): void
    {
        $html = '<figure class="carve-figure-group">' . self::panel('a.png', 'a') . self::panel('b.png', 'b')
            . '<figcaption>G</figcaption></figure>';
        self::assertSame(["::: figure\n![a](a.png)\n^ a\n\n![b](b.png)\n^ b\n:::\n^ G\n", []], self::imported($html));
    }

    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function referenceRebuilds(): array
    {
        $ref = '<p><a href="#n" data-carve-ref="n">n</a></p><h1 id="n">n</h1>';
        $tail = "\n\n[n][n]\n\n{#n}\n= n\n";

        return [
            'figure group' => ['<figure><p>x</p><p>y</p></figure>' . $ref, "::: figure\nx\n\ny\n:::" . $tail, []],
            'repaired group' => [
                '<figure><figure><p>x</p><figcaption>y</figcaption></figure><figcaption>z</figcaption></figure>' . $ref,
                ":::: figure\n{.figure}\n:::\nx\n\ny\n:::\n::::\n^ z" . $tail,
                ['import-structure-repaired'],
            ],
            'attributed break' => ['<p>a<br id="x">b</p>' . $ref, "a\\\nb" . $tail, ['field-unspellable']],
        ];
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('referenceRebuilds')]
    public function testReferenceRebuildReadsTreeWithoutHiddenSources(string $html, string $source, array $codes): void
    {
        self::assertSame([$source, $codes], self::imported($html));
    }

    /**
     * @return array{string, array<string>}
     */
    private static function imported(string $html): array
    {
        $result = Carve::importDocument($html);

        return [$result->source, array_map(static fn ($d): string => $d->code->value, $result->diagnostics)];
    }

    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    private static function panel(string $src, ?string $caption = null): string
    {
        $cap = $caption === null ? '' : '<figcaption>' . $caption . '</figcaption>';

        return '<figure class="carve-figure-panel"><img src="' . $src . '" alt="' . basename($src, '.png') . '">' . $cap . '</figure>';
    }
}

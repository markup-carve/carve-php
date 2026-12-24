<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The page pass of the `word` and `google-docs` adapters (C2-M-122 to C2-M-124). The Word inputs are typed by hand in the
 * shape Word writes, not captured from Word.
 */
final class PageBreaks8617Test extends TestCase
{
    /**
     * @var string
     */
    private const BREAK = "{.page-break}\n***\n";

    /**
     * @return array<string, array{array{id: string, input: string, options: array{adapter: string, rawHtml?: bool},
     *     carve: string, children: array<mixed>, codes: array<string>}}>
     */
    public static function cases(): array
    {
        $cases = json_decode((string)file_get_contents(__DIR__ . '/page-breaks-8617.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_combine(array_column($cases, 'id'), array_map(static fn (array $case): array => [$case], $cases));
    }

    /**
     * @param array{id: string, input: string, options: array{adapter: string, rawHtml?: bool},
     *     carve: string, children: array<mixed>, codes: array<string>} $case
     */
    #[DataProvider('cases')]
    public function testSpecCase(array $case): void
    {
        $result = HtmlImporter::import($case['input'], $case['options']);
        self::assertSame($case['carve'], $result->source);
        $tree = json_decode(Carve::encodeTree($result->tree), true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals($case['children'], $tree['children']);
        self::assertSame($case['codes'], array_column($result->jsonSerialize()['diagnostics'], 'code'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function ruledShapes(): array
    {
        $break = self::BREAK;
        $use = '{{ $g }}' . "\n";

        return [
            'block snippet' => ['<p data-carve-snippet="1:block:$g" style="break-before:page"></p>', "$break\n$use"],
            'inline snippet' => [
                '<p style="break-before:page"><span data-carve-snippet="1:inline:$g"></span></p>', "$break\n$use",
            ],
            'unread snippet' => ['<p data-carve-snippet="1:inline:$g" style="break-before:page"></p>', $break],
            'repeated ordinal' => [
                '<p data-carve-snippet="1:block:$g"></p><p data-carve-snippet="1:block:$g" style="break-before:page"></p>',
                "$use\n$break",
            ],
            'carrier inside code' => [
                '<p><code><span data-carve-snippet="1:inline:$x">foo</span></code></p>'
                    . '<p style="break-before:page" data-carve-snippet="1:block:$g"></p>',
                "`foo`\n\n$break\n$use",
            ],
            'piece without a colon' => ['<p style="break-before:page;break-before">a</p>', "$break\n{style=break-before}\na\n"],
            'comment mark in parentheses' => [
                '<p style="background:url(/*);break-before:page">a</p>', "$break\n{style=background:url(/*)}\na\n",
            ],
            'comments beside a name and a value' => [
                '<p style="page-break-before/* a;b */:/* c */always;color:red">a</p>', "$break\n{style=color:red}\na\n",
            ],
            'section' => ['<section id="s"><h1 style="break-before:page">A</h1></section>', "$break\n{#s}\n= A\n"],
            'section with its own break' => [
                '<p style="break-after:page">z</p><section style="break-before:page"><h1 style="break-before:page">A</h1></section>',
                "z\n\n$break\n= A\n",
            ],
            'nested section' => [
                '<section><h1>A</h1><section><h2 style="break-before:page;break-after:page">B</h2><p>c</p></section></section>',
                "= A\n\n$break\n== B\n\n$break\nc\n",
            ],
            'dropped section heading' => [
                '<section><h1 style="break-before:page"></h1><p>a</p></section>', ":::\n{.page-break}\n***\n\na\n:::\n",
            ],
            'comment' => [
                '<p style="color:red;/* font-size:12pt;page-break-before:always; */">a</p>',
                "{style=\"color:red;/* font-size:12pt;page-break-before:always; */\"}\na\n",
            ],
            'unclosed comment' => ['<p style="/* a;break-before:page">a</p>', "{style=\"/* a;break-before:page\"}\na\n"],
            'comments in a declaration' => ['<p style="/* it\'s; */break-before/**/:/* ( */page">a</p>', "$break\na\n"],
            'comment mark in a string' => [
                '<p style="font-family:\'/*\';break-before:page">a</p>', "$break\n{style=\"font-family:'/*'\"}\na\n",
            ],
        ];
    }

    #[DataProvider('ruledShapes')]
    public function testRuledShapeOfCarve8653(string $html, string $source): void
    {
        foreach (['word', 'google-docs'] as $adapter) {
            self::assertSame($source, HtmlImporter::import($html, ['adapter' => $adapter])->source, $adapter);
        }
    }

    public function testGoogleDocsStyleCleaningKeepsTheComment(): void
    {
        $html = '<p><span style="/* a;break-before:page; */">a</span></p>';
        self::assertSame(
            "[a]{style=\"/* a;break-before: page; */\"}\n",
            HtmlImporter::import($html, ['adapter' => 'google-docs'])->source,
        );
    }

    public function testSectionHeadingWithBreakReportsNothing(): void
    {
        $html = '<section id="s"><h1 style="break-before:page">A</h1></section>';
        self::assertSame([], HtmlImporter::import($html, ['adapter' => 'word'])->jsonSerialize()['diagnostics']);
    }

    public function testNoteOrderDoesNotDependOnPageBreak(): void
    {
        $html = '<p>x<a href="#_ftn1" name="_ftnref1">[1]</a></p><p style="mso-list:l0 level1 lfo1">'
            . '<span style="mso-list:Ignore">1.</span><a href="#_ftnref1" name="_ftn1">[1]</a> Note.</p>'
            . '<p style="mso-list:l0 level2 lfo1"><span style="mso-list:Ignore">a.</span>Sub</p>';
        $expected = "x[^1]\n\na. Sub\n\n[^1]: [1.]{} Note.\n";
        $read = static fn (string $input): string => HtmlImporter::import($input, ['adapter' => 'word'])->source;
        self::assertSame($expected, $read($html));
        self::assertSame(self::BREAK . "\n" . $expected, $read('<p style="break-before:page"></p>' . $html));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function siblings(): array
    {
        $break = self::BREAK;

        return [
            'rule, then break in front' => ['<hr style="break-after:page"><p style="break-before:page">B</p>', "$break\nB\n"],
            'break behind, then rule' => [
                '<p style="break-after:page">A</p><!-- c --><hr class="x" style="break-before:page"><p>B</p>',
                "A\n\n{.x .page-break}\n***\n\nB\n",
            ],
            'break behind, then dropped paragraph' => [
                '<p style="break-after:page">One</p><p><br style="page-break-before:always"></p><p>Two</p>', "One\n\n$break\nTwo\n",
            ],
            'no break' => ['<hr style="break-before:auto">', "{style=break-before:auto}\n***\n"],
            'dropped list paragraph' => [
                '<p class=MsoNormal>A</p><p style="mso-list:l0 level1 lfo1;break-before:page"></p>', "A\n\n$break",
            ],
            'important' => [
                '<p style="break-before:page!important;color:red !important">B</p>', "$break\n{style=\"color:red !important\"}\nB\n",
            ],
        ];
    }

    #[DataProvider('siblings')]
    public function testSiblingShape(string $html, string $source): void
    {
        self::assertSame($source, HtmlImporter::import($html, ['adapter' => 'word'])->source);
    }

    /**
     * @return array<array{string}>
     */
    public static function unchanged(): array
    {
        return [
            ['<figure><img src="x" alt="x"><figcaption style="break-before:page">c</figcaption></figure>'],
            ['<details><summary style="break-before:page">s</summary><p>a</p></details>'],
            ['<div role="heading" aria-level="7"><span style="break-before:page">h</span></div>'],
            ['<table><caption><p style="break-before:page">c</p></caption><tr><td>a</td></tr></table>'],
            ['<p style="break-before:avoid">a</p>'],
            ['<table><tr><td>a</td><td><p><br style="page-break-before:always"></p></td></tr></table>'],
        ];
    }

    #[DataProvider('unchanged')]
    public function testPlaceWithoutPageBreakReadsAsGeneric(string $html): void
    {
        $read = static fn (string $adapter): string => HtmlImporter::import($html, ['adapter' => $adapter])->source;
        self::assertSame($read('generic'), $read('word'));
    }

    public function testEveryOtherAdapterKeepsTheDeclaration(): void
    {
        foreach (['generic', 'tiptap', 'prosemirror', 'ckeditor', 'tinymce'] as $adapter) {
            $result = HtmlImporter::import('<p style="break-before:page">Two</p>', ['adapter' => $adapter]);
            self::assertSame("{style=break-before:page}\nTwo\n", $result->source, $adapter);
        }
    }
}

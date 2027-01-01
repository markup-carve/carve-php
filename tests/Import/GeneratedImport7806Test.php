<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Import of shapes that generated input found.
 */
final class GeneratedImport7806Test extends TestCase
{
    /**
     * @return iterable<string, array{\MarkupCarve\Carve\Option\ImportFormat, string, string, list<string>}>
     */
    public static function imports(): iterable
    {
        $carrier = static fn (string $attrs, string $lang): string => '<p><a href="/u" data-carve-ref="l" data-carve-ref-attrs="'
            . $attrs . '" lang="' . $lang . '">a</a></p>';

        yield 'definition language beside a lang that is no tag' => [
            ImportFormat::Html, $carrier('{:en}', 'en_US'), "[a][l]{lang=en_US}\n\n{:en}\n[l]: /u\n", [],
        ];

        yield 'definition language that hides its own lang key' => [
            ImportFormat::Html, $carrier('{:en lang=en_US}', 'en_US'), "[a][l]{lang=en_US}\n\n{:en lang=en_US}\n[l]: /u\n", [],
        ];

        yield 'definition with a lang key alone' => [
            ImportFormat::Html, $carrier('{lang=en_US}', 'en_US'), "[a][l]\n\n{lang=en_US}\n[l]: /u\n", [],
        ];

        yield 'collapsed reference beside the key 1' => [
            ImportFormat::Html,
            '<a href=u data-carve-ref=1>x</a> <a href=v data-carve-ref=- data-carve-ref-collapsed>-</a>',
            "[x][1] [-][]\n\n[1]: u\n\n[-]: v\n",
            [],
        ];

        foreach ([ImportFormat::Markdown, ImportFormat::Gfm] as $format) {
            yield 'denied autolink in ' . $format->value => [
                $format, "<javascript:x> <https://a.b>\n", "javascript:x <https://a.b>\n", ['import-destination-denied'],
            ];
        }

        yield 'heading behind an open comment in raw HTML' => [
            ImportFormat::Gfm,
            "- <h1>q</h1>\n  <!-- x\n\n# Foo\n\n[l](#FOO)\n",
            "- ```=html\n  <h1>q</h1>\n  <!-- x\n  ```\n\n= Foo\n\n[l](#Foo)\n",
            ['link-fragment-case-rewritten'],
        ];

        foreach (
            [
                'a link' => ['<a href="v"><u>[</u><del>](u)</del></a>', '[{_\\[_}{-\\](u)-}](v)'],
                'the outer text' => ['<a href="v">[<u>x</u>](u)</a>', '[\\[{_x_}\\](u)](v)'],
                'a full reference' => ['<a href="v"><u>[a</u><b>][b]</b></a>', '[{_\\[a_}*\\]\\[b\\]*](v)'],
                'an attribute block' => ['<a href="v"><u>[a</u><b>]{.b}</b></a>', '[{_\\[a_}*\\]{.b}*](v)'],
                'a note' => ['<a href="v"><u>^[</u>]</a>', '[{_^\\[_}\\]](v)'],
                'a span' => ['<span class="c"><u>[</u><b>](u)</b></span>', '[{_\\[_}*\\](u)*]{.c}'],
                'a pair that forms nothing' => ['<a href="v"><u>[</u>]</a>', '[{_[_}]](v)'],
            ] as $name => [$html, $source]
        ) {
            yield 'bracket pair across marks: ' . $name => [ImportFormat::Html, $html, $source . "\n", []];
        }

        foreach (
            [
                'closed by it' => ["- {% a\nb %}\n", "- {% a\n\nb %}\n"],
                'behind an indented line' => ["1. {% a\n   c\nb %}\nd\n", ". \\{% a\n  c\n  b %}\n  d\n"],
                'in a later block' => ["- x\n\n  {% a\nb\n", "- x\n\n  {% a\n\nb\n"],
                'below a text, which is no list' => ["x\n- {% a\nb\n", "x\n- {% a\nb\n"],
                'that is the next item' => ["- {% a\n- b %}\n", "- {% a\n- b %}\n"],
                'in the text of an item' => ["- x\n  - {% a\nb\n", "- x\n  \\- {% a\n  b\n"],
                'in an item behind a blank line' => ["- x\n\n  - {% a\nb\n", "- x\n  - {% a\n\nb\n"],
                'behind a heading' => ["# h\n- {% a\nb\n", "= h\n\n- {% a\n\nb\n"],
                'below a number with a box' => ["1. [x]\n  - {% a\nb\n", ". [x]\n  \\- {% a\n  b\n"],
                'behind a fence that is text' => ["x\n~~~\n~~~\n- {% a\nb\n", "x\n~~~\n~~~\n- {% a\nb\n"],
                'behind a comment with text' => ["{% a } tail %}\n- {% a\nb\n", "{%%} tail %}\n- {% a\nb\n"],
                'behind a word with a dot' => ["Hello. text\n- {% a\nb\n", "Hello. text\n- {% a\nb\n"],
                'in an item below a task' => ["- [x]\n  - {% a\nb\n", "- [x] - {% a\n\nb\n"],
                'in a second item' => ["- x\n- {% a\nb\n", "- x\n- {% a\n\nb\n"],
            ] as $name => [$input, $source]
        ) {
            yield 'line below an open Djot comment of an item: ' . $name => [ImportFormat::Djot, $input, $source, []];
        }

        yield 'empty Djot heading with a tab' => [ImportFormat::Djot, "#\t\n", "\n", ['structure-unspellable']];
        yield 'Djot heading with a tab' => [ImportFormat::Djot, "#\ta\n#\tb\n", "= a\n  b\n", []];
        yield 'Djot heading of another level behind a tab' => [ImportFormat::Djot, "# a\n##\tb\n", "= a\n\n== b\n", []];
        yield 'text beside a code block that loses its title' => [
            ImportFormat::Djot,
            "::: |\n</#sec> ^2\n\n``` \"T\"\n",
            "\\::: |\n\\</\\#sec> ^2\n\n```\n```\n",
            ['field-unspellable'],
        ];

        yield 'Djot tab behind a run in a paragraph' => [ImportFormat::Djot, "a\n#\tb\n", "a\n#\tb\n", []];
    }

    /**
     * @param \MarkupCarve\Carve\Option\ImportFormat $format
     * @param string $input
     * @param string $source
     * @param list<string> $codes
     */
    #[DataProvider('imports')]
    public function testTheImport(ImportFormat $format, string $input, string $source, array $codes): void
    {
        $result = Carve::importDocument($input, host: new PhpImport(from: $format));

        self::assertSame($source, $result->source);
        $losses = array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel !== Channel::ImportAssessment,
        );
        self::assertSame($codes, array_values(array_map(static fn (Diagnostic $d): string => $d->code->value, $losses)));
    }
}

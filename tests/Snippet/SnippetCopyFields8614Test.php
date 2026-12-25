<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-091, C2-X-022: a snippet in the caption of a claimed fence reads as the text written there (carve#8614).
 */
final class SnippetCopyFields8614Test extends TestCase
{
    /**
     * @var array
     */
    private const EXTENSIONS = ['carve.glossary', 'carve.term', 'carve.index', 'carve.fencedRender.mermaid'];

    #[DataProvider('captions')]
    public function testACaptionReadsAsWithoutTheSnippet(string $content, string $caption): void
    {
        $fence = "```mermaid\ngraph\n```\n^ Cap ";
        foreach ([$fence . $content . "\n", '{$s}: ' . $content . "\n\n" . $fence . '{{ $s }}' . "\n"] as $source) {
            $html = Carve::render($source, Opts::of(['extensions' => self::EXTENSIONS]));
            self::assertStringContainsString("<figcaption>Cap $caption</figcaption>", $html);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function captions(): iterable
    {
        yield 'language in a term' => [':term[:b[text]{:fr}]', '<span class="ext-term"><span class="ext-b" lang="fr">text</span></span>'];
        yield 'empty term' => [':term[]', '<span class="ext-term"></span>'];
        yield 'empty term with a class' => [':term[]{.k}', '<span class="ext-term k"></span>'];
        yield 'class in a nested term' => [
            ':term[*:term[:b[x]{:de .k}]*]',
            '<span class="ext-term"><strong><span class="ext-term"><span class="ext-b k" lang="de">x</span></span></strong></span>',
        ];
    }

    /**
     * C2-N-091: a copied index marker reads as the text written in the caption, which no extension claims.
     */
    public function testAnIndexMarkerReadsAsWritten(): void
    {
        foreach (['ABC', ''] as $term) {
            $source = '{$s}: a :index[' . $term . '] b' . "\n\n```mermaid\ngraph\n```\n" . '^ Cap {{ $s }}' . "\n";
            $html = Carve::render($source, Opts::of(['extensions' => self::EXTENSIONS]));
            self::assertStringContainsString('<figcaption>Cap a <span class="ext-index">' . $term . '</span> b</figcaption>', $html);
        }
    }

    /**
     * C2-H-075: a semantic key of an extension stays an attribute, also in the fallback of a term.
     */
    public function testATermKeepsASemanticKeyAsAnAttribute(): void
    {
        $tree = Carve::parse(":term[:b[x]{kbd}]\n", Opts::of(['extensions' => ['carve.term']]));
        self::assertSame("<p><span class=\"ext-b\" KBD=\"\">x</span></p>\n", Carve::render($tree) . "\n");
    }

    public function testTheFigureOfALongDescriptionKeepsItsFields(): void
    {
        $caption = ['type' => 'caption', 'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'C']]]]];
        $figure = [
            'type' => 'block_extension',
            'name' => 'x.c',
            'version' => '1',
            'children' => [],
            'attrs' => ['classes' => ['k']],
            'lang' => 'de',
            'dir' => 'rtl',
            'fallback' => [['type' => 'code_block', 'syntax' => 'y', 'value' => 'v', 'caption' => $caption]],
        ];
        $use = [['type' => 'snippet_use', 'name' => 's', 'mode' => 'inline']];
        $tree = Opts::doc([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'snippet_definition',
                    'name' => 's',
                    'children' => [['type' => 'image', 'src' => 'u', 'alt' => 'a', 'longDescription' => [$figure]]],
                ],
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'inline_extension', 'name' => 'x.t', 'version' => '1', 'children' => [], 'fallback' => $use]],
                ],
            ],
            'extensions' => [
                ['name' => 'x.c', 'version' => '1', 'required' => false, 'slots' => []],
                ['name' => 'x.t', 'version' => '1', 'required' => false, 'slots' => []],
            ],
        ]);

        self::assertStringContainsString('<figure class="k" lang="de" dir="rtl">', Carve::render($tree));
    }
}

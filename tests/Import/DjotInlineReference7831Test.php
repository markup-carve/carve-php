<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\Hub\DjotHtml;
use MarkupCarve\Carve\Import\Hub\Sink;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7831: Djot import reads what djot.js reads. The expected sources and codes are carve-js output.
 */
final class DjotInlineReference7831Test extends TestCase
{
    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function sources(): array
    {
        return [
            'word attributes after a comment' => ["abc{% x %}def{.c}\n", "[abcdef]{.c}\n", []],
            'no attributes on a table row' => ["| a |{.c}\n", "\\| a [|]{.c}\n", []],
            'line below an open group in a quote' => ["> {% a\nb %}\n", "> {% a\n\nb %}\n", []],
            'line below a group in a quote' => ["> {%a\n>  b %}\nc\n", ">\n\nc\n", []],
            'dedented group line in a quote' => ["> {.a\n> b=1}\n> c\n", "> \\{.a\n> > b=1}\n> c\n", []],
            'group closed by the end' => ["{#a\n    b %}\n", "\n", ['import-attribute-dropped']],
            'attribute line in a note of an item' => [
                "- [^n]: a\n    {.c}\nb\n\nr[^n]\n",
                "- %%\n\n[^n]: a\n  b\n\nr[^n]\n",
                ['import-whitespace-normalized'],
            ],
            'blank line after a note in an item' => [
                "- [^n]: x\n\n- b\n\nr[^n]\n",
                "- %%\n- b\n\n[^n]: x\n\nr[^n]\n",
                [],
            ],
            'list column behind a non-ASCII note label' => [
                "[^é]: - a\n       - b\n\nr[^é]\n",
                "[^é]: - a\n        \\- b\n\nr[^é]\n",
                [],
            ],
            'hard break at the end of a term' => [": x\\\n\n  d\n", ":: x\n: d\n", []],
            'attribute names of a note call by case' => [
                "a[^1]{ROLE=q role=r}\n\n[^1]: n\n",
                "a[^1]{role=r}\n\n[^1]: n\n",
                [],
            ],
            'link to a heading in a note' => [
                "[^1]: # \"\"\n\n[^1] [text][\"\"]\n",
                "[^1]: {id=\"\\\"\\\"\"}\n  = ““\n\n[^1] [text](#%22%22)\n",
                [],
            ],
            'run of seven hyphens' => ["a-------b\n", "a—––b\n", []],
            'marker below text in a quote' => [
                "> x\n> - {.x}\ntext\n",
                "> x\n> -\n> text\n",
                ['import-whitespace-normalized'],
            ],
            'space between comments' => ["# {% c %} {% d %}\n", "= {%%}\n", ['structure-unspellable']],
            'attributes of a note call that the render writes' => [
                "a[^1]{.x role=q href=u}\n\n[^1]: n\n",
                "a[^1]{.x role=q href=u}\n\n[^1]: n\n",
                [],
            ],
        ];
    }

    /**
     * @param string $djot
     * @param string $carve
     * @param list<string> $codes
     */
    #[DataProvider('sources')]
    public function testReadsAsDjotJs(string $djot, string $carve, array $codes): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));

        $this->assertSame($carve, $result->source);
        $this->assertSame($codes, array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function deepSources(): array
    {
        return [
            'quotes' => [str_repeat('> ', 300) . "x\n"],
            'links' => [str_repeat('[x', 201) . 'y' . str_repeat('](u)', 201)],
            'long labels' => [str_repeat('[x', 1800) . str_repeat('y', 42000) . str_repeat('][]', 1800)],
        ];
    }

    #[DataProvider('deepSources')]
    public function testNestingPastTheTreeLimitIsRefused(string $djot): void
    {
        try {
            Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));
            $this->fail('A deeper nesting must be refused.');
        } catch (ImportInputError $e) {
            $this->assertStringContainsString('nesting limits', $e->getMessage());
        }
    }

    public function testNestedImagesHoldTheirTextOnce(): void
    {
        $djot = str_repeat('![x', 900) . str_repeat('y', 30000) . str_repeat('](u)', 900);
        $alt = str_repeat('x', 900) . str_repeat('y', 30000);
        $this->assertStringStartsWith('<p><img alt="' . $alt . '"', DjotHtml::html($djot, new Sink()));
        memory_reset_peak_usage();
        $before = memory_get_usage();
        DjotHtml::html($djot, new Sink());

        $this->assertLessThan(10_000_000, memory_get_peak_usage() - $before);
    }

    public function testACarrierNoElementReadsIsReported(): void
    {
        $result = Carve::importDocument('<p><span data-carve-ref="r">x</span></p>', ...Opts::import(['from' => 'html']));

        $this->assertSame("[x]{}\n", $result->source);
        $this->assertSame('import-carrier-ignored', ($result->diagnostics[0] ?? null)?->code->value);
    }
}

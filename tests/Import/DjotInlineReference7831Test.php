<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportInputReason;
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

    public function testNestingPastTheTreeLimitIsRefused(): void
    {
        try {
            Carve::importDocument(str_repeat('> ', 300) . "x\n", ...Opts::import(['from' => 'djot']));
            $this->fail('A deeper nesting must be refused.');
        } catch (ImportInputError $e) {
            $this->assertSame(ImportInputReason::TooDeep, $e->reason);
        }
    }

    public function testACarrierNoElementReadsIsReported(): void
    {
        $result = Carve::importDocument('<p><span data-carve-ref="r">x</span></p>', ...Opts::import(['from' => 'html']));

        $this->assertSame("[x]{}\n", $result->source);
        $this->assertSame('import-carrier-ignored', ($result->diagnostics[0] ?? null)?->code->value);
    }
}

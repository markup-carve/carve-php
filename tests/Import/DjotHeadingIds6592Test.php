<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6592 and carve-php#6593: Djot ids outside ASCII, and references to headings with smart punctuation.
 * Expected values are those of carve-js.
 */
final class DjotHeadingIds6592Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function ids(): iterable
    {
        yield 'a German id' => ["{#ü}\n# T\n", "{id=\"ü\"}\n= T\n", []];
        yield 'an id and a class' => ["{#über .c}\n# T\n", "{id=\"über\"}\n= T\n", ['import-attribute-dropped']];
        yield 'an id of another script' => ["{#日本}\n# T\n", "{id=\"日本\"}\n= T\n", []];
        yield 'an id with an apostrophe' => ["{#it's}\n# T\n", "{id=\"it's\"}\n= T\n", []];
        yield 'an id with a double quote' => ["{#a\"b}\n# T\n", "{id=\"a\\\"b\"}\n= T\n", []];
        yield 'over two lines' => ["{.c\n #ü}\n# T\n", "{id=\"ü\"}\n= T\n", ['import-attribute-dropped']];
        yield 'beside a quoted value' => ["{#ü k=\"v #x\"}\npara\n", "{id=\"ü\" k=\"v #x\"}\npara\n", []];
        yield 'beside a value with a closing brace' => [
            "{k=\"a } b\" #it's}\n# T\n",
            "{id=\"it's\"}\n= T\n",
            ['import-attribute-dropped'],
        ];

        yield 'behind a comment with a quote' => ["{% \" % #it's}\n# T\n", "{id=\"it's\"}\n= T\n", []];
        yield 'in a comment behind a word' => ["w{% x #ü} x\n", "w x\n", []];
        yield 'in a quote' => ["> {#ü}\n> # T\n", "> {id=\"ü\"}\n> = T\n", []];
        yield 'in a footnote' => ["[^1]\n\n[^1]: {#ü}\n     # T\n", "[^1]\n\n[^1]: {id=\"ü\"}\n  = T\n", []];
        yield 'referenced' => ["[T][]\n\n{#ü}\n# T\n", "[T](#ü)\n\n{id=\"ü\"}\n= T\n", []];
        yield 'on a span, a word and emphasis' => [
            "[a]{#ü} b{#é} *c*{#it's}\n",
            "[a]{id=\"ü\"} [b]{id=\"é\"} *c*{id=\"it's\"}\n",
            [],
        ];

        yield 'text after a group with an apostrophe' => ["{#it's}x\n", "x\n", []];
        yield 'an id that ends at a no-break space' => ["{#a b}\n# T\n", "{\\#a b}\n\\# T\n", []];
    }

    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function references(): iterable
    {
        yield 'an apostrophe' => ["# it's\n\n[text][it's]\n", "= it’s\n\n[text](#it-s)\n", []];
        yield 'a dash run' => ["# T--x\n\n[text][T--x] [T--x][]\n", "= T–x\n\n[text](#T-x) [T–x](#T-x)\n", []];
        yield 'an ellipsis' => ["# wait...\n\n[text][wait...]\n", "= wait…\n\n[text](#wait)\n", []];
        yield 'a quote pair has no text' => [
            "# say \"hi\"\n\n[say \"hi\"][] [text][say hi]\n",
            "= say “hi”\n\n[say “hi”](#say-hi) [text](#say-hi)\n",
            [],
        ];

        yield 'a quote pair is not its source' => [
            "# say \"hi\"\n\n[text][say \"hi\"]\n",
            "= say “hi”\n\n[text][say \"hi\"]\n",
            ['structure-unspellable'],
        ];

        yield 'an unpaired quote' => ["# 5\" pipe\n\n[text][5\" pipe]\n", "= 5“ pipe\n\n[text](#s-5-pipe)\n", []];
        yield 'a typographic apostrophe' => [
            "# it’s\n\n[text][it’s] [it's][]\n",
            "= it’s\n\n[text](#it-s) \\[it’s]\\[]\n",
            ['structure-unspellable'],
        ];

        yield 'both kinds of dash' => [
            "# a -- b – c\n\n[text][a -- b – c] [a -- b – c][]\n",
            "= a – b – c\n\n[text](#a-b-c) [a – b – c](#a-b-c)\n",
            [],
        ];

        yield 'in emphasis' => ["# *it's* so\n\n[text][it's so]\n", "= *it’s* so\n\n[text](#it-s-so)\n", []];
        yield 'an escaped apostrophe' => ["# a\\'b\n\n[text][a\\'b]\n", "= a\\'b\n\n[text](#a-b)\n", []];
        yield 'a quote pair that closes around an opener' => ["# a 'b _c' d_\n", "= a ‘b \\_c’ d_\n", []];
        yield 'a definition' => ["[it's]: /u\n\n[it's][] [x][it's]\n", "[it’s](/u) [x](/u)\n", []];
        yield 'a heading in a footnote' => [
            "[^1] [text][it's]\n\n[^1]: # it's\n",
            "[^1] [text](#it's)\n\n[^1]: {id=\"it's\"}\n  = it’s\n",
            [],
        ];

        yield 'a footnote heading with typographic text' => [
            "[^1]\n\n[^1]: # L’été\n",
            "[^1]\n\n[^1]: {id=\"L’été\"}\n  = L’été\n",
            [],
        ];

        yield 'an id that is taken' => ["{#T}\n# X\n\n# T\n\n[T][]\n", "{#T}\n= X\n\n= T\n\n[T](#T-2)\n", []];
    }

    /**
     * @param string $input
     * @param string $expected
     * @param array<string> $codes
     */
    #[DataProvider('ids')]
    #[DataProvider('references')]
    public function testImport(string $input, string $expected, array $codes): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame($codes, array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics));
    }
}

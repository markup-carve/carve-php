<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownDialectFlags7193Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string, bool>}>
     */
    public static function dialectCases(): array
    {
        return [
            'ticket' => [
                "::: note\nhi\n:::\n\n[t]{.c} ^[foot]\n", "::: note\nhi\n:::\n\n[t]{.c} ^[foot]\n",
                ['fencedDivs' => true, 'attributes' => true, 'inlineFootnotes' => true],
            ],
            'fence title and list' => [
                "::: warning \"Careful\"\n- a\n- b\n:::\n", "::: warning \"Careful\"\n- a\n- b\n:::\n", ['fencedDivs' => true],
            ],
            'nested fence lengths' => [":::: x\n::: y\ninner\n:::\n::::\n", ":::: x\n::: y\ninner\n:::\n::::\n", ['fencedDivs' => true]],
            'fence shifted three columns' => ["   ::: note\nhi\n   :::\n", "::: note\nhi\n:::\n", ['fencedDivs' => true]],
            'unclosed fence' => ["::: note\nunclosed\n", "::: note\nunclosed\n:::\n", ['fencedDivs' => true]],
            'quote fence' => ["::: >\nquoted\n:::\n", "> quoted\n", ['fencedDivs' => true]],
            'inline attrs' => ["a *b*{.c} `d`{#i} [e](u){k=v} b\n", "a /b/{.c} `d`{#i} [e](u){k=v} b\n", ['attributes' => true]],
            'block attrs in item' => ["- {.c}\n  para [t]{.d}\n", "- {.c}\n  para [t]{.d}\n", ['attributes' => true]],
            'block attrs above blank' => ["{.c}\n\npara\n", "{.c}\n\npara\n", ['attributes' => true]],
            'block attrs under text' => ["x\n{.c}\npara\n", "x\n{.c}\npara\n", ['attributes' => true]],
            'blank quote after block attrs' => ["> {.c}\n>\n> para\n", "> {.c}\n>\n> para\n", ['attributes' => true]],
            'note body and empty note' => [
                "a ^[*em* [l](u)] b ^[] c\n", "a ^[/em/ [l](u)] b ^[] c\n", ['inlineFootnotes' => true],
            ],
            'nested span and note' => ["[a ^[b]]{.c}\n", "[a ^[b]]{.c}\n", ['attributes' => true, 'inlineFootnotes' => true]],
            'combined within fence' => [
                "::: note\n{.c}\n# h\n:::\n", "::: note\n{.c}\n= h\n:::\n", ['fencedDivs' => true, 'attributes' => true],
            ],
            'consecutive lists' => ["a [x](u){.c}{#id} b\n", "a [x](u){#id .c} b\n", ['attributes' => true]],
            'code bracket' => ["a ^[`x]y`] b\n", "a ^[`x]y`] b\n", ['inlineFootnotes' => true]],
        ];
    }

    #[DataProvider('dialectCases')]
    public function testFlagsMatchMergedJavaScript(string $input, string $expected, array $flags): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => $from] + $flags))->source, $from);
        }
    }

    public function testAbbreviationDefaultsAndOverride(): void
    {
        $input = "*[HTML]: HyperText\n\nHTML here\n";
        self::assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
        self::assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'markdown', 'abbreviations' => true]))->source);
        self::assertSame(
            "\\*[HTML]: HyperText\n\nHTML here\n",
            Carve::importDocument($input, ...Opts::import(['from' => 'markdown']))->source,
        );
        self::assertSame(
            "\\*[HTML]: HyperText\n\nHTML here\n",
            Carve::importDocument($input, ...Opts::import(['from' => 'gfm', 'abbreviations' => false]))->source,
        );
    }

    public function testFlagsRejectWrongFormatAndType(): void
    {
        foreach (['fencedDivs', 'attributes', 'inlineFootnotes', 'abbreviations'] as $name) {
            foreach (['djot', 'html'] as $from) {
                try {
                    Carve::importDocument('x', ...Opts::import(['from' => $from, $name => true]));
                    self::fail($name . ' was accepted for ' . $from);
                } catch (CarveOptionError $error) {
                    self::assertSame('option ' . $name . ': Markdown or GFM only', $error->getMessage());
                }
            }
            try {
                Carve::importDocument('x', ...Opts::import(['from' => 'gfm', $name => 1]));
                self::fail($name . ' accepted an integer');
            } catch (CarveOptionError $error) {
                self::assertSame('option ' . $name . ': not a boolean', $error->getMessage());
            }
        }
    }

    public function testLongNotesAndUnclosedBracketsStayWithinTheImportBudget(): void
    {
        $body = trim(str_repeat('word ', 400));
        $source = "a ^[{$body}] b\n";
        self::assertSame($source, Carve::importDocument($source, ...Opts::import(['from' => 'gfm', 'inlineFootnotes' => true]))->source);

        $excess = Linearity::excess(static fn () => self::importUnclosed(500), static fn () => self::importUnclosed(4000), 8);
        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    public function testAQuadraticImportFails(): void
    {
        $import = static fn (int $count): string => self::importUnclosed($count);

        self::assertGreaterThan(Linearity::LIMIT, Linearity::quadraticExcess($import, 250, 16));
    }

    private static function importUnclosed(int $count): string
    {
        $options = Opts::import(['from' => 'gfm', 'inlineFootnotes' => true, 'attributes' => true]);

        return Carve::importDocument(str_repeat('^[a ', $count) . "\n", ...$options)->source;
    }

    public function testNestedContentKeepsOtherEnabledDialects(): void
    {
        $options = ['math' => true, 'highlight' => true, 'attributes' => true, 'inlineFootnotes' => true];
        foreach (['markdown', 'gfm'] as $from) {
            self::assertSame(
                "a ^[\$`a` {=hi=}] [x \$`b`]{.c}\n",
                Carve::importDocument("a ^[\$a\$ ==hi==] [x \$b\$]{.c}\n", ...Opts::import(['from' => $from] + $options))->source,
            );
        }
    }

    public function testNestedContentKeepsDocumentReferenceForms(): void
    {
        $options = ['from' => 'gfm', 'attributes' => true, 'inlineFootnotes' => true];
        foreach (['^[see [x][r]]', '[see [x][r]]{.c}', '^[see [x][]]'] as $input) {
            $source = $input . "\n\n[r]: /url\n";
            if (str_contains($input, '[x][]')) {
                $source = $input . "\n\n[x]: /url\n";
            }
            self::assertSame($source, Carve::importDocument($source, ...Opts::import($options))->source);
        }
    }

    public function testNestedGfmLinksKeepTheirAssessments(): void
    {
        foreach (['^[see [x](javascript:x)]', '[see [x](javascript:x)]{.c}'] as $input) {
            $result = Carve::importDocument(
                $input . "\n",
                ...Opts::import(['from' => 'gfm', 'attributes' => true, 'inlineFootnotes' => true]),
            );
            self::assertSame(
                ['markdown-paragraph', 'markdown-link', 'import-destination-denied'],
                $result->codes(),
            );
            self::assertSame('degraded', $result->diagnostics[0]->fidelity?->value);
            self::assertSame('degraded', $result->diagnostics[1]->fidelity?->value);
            self::assertSame(1, $result->diagnostics[1]->sourceLine);
        }
    }

    public function testBlockAttributeAdjacencyAfterFrontmatter(): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            foreach (['', "\n"] as $gap) {
                $input = "---\na: b\n---\n{.c}\n" . $gap . "para\n";
                $expected = "---\na: b\n---\n\n{.c}\n" . $gap . "para\n";
                self::assertSame(
                    $expected,
                    Carve::importDocument($input, ...Opts::import(['from' => $from, 'attributes' => true]))->source,
                );
            }
        }
    }

    public function testImageAltKeepsNestedDialectText(): void
    {
        $cases = [
            '![x ^[*note*]](u)' => '![x note](u)',
            '![x [note]{.c}](u)' => '![x note](u)',
            '![x ^[<b>raw</b>]](u)' => '![x raw](u)',
        ];
        foreach (['markdown', 'gfm'] as $from) {
            foreach ($cases as $input => $expected) {
                self::assertSame(
                    $expected . "\n",
                    Carve::importDocument(
                        $input . "\n",
                        ...Opts::import(['from' => $from, 'attributes' => true, 'inlineFootnotes' => true]),
                    )->source,
                );
            }
        }
    }

    public function testDocumentFootnotesReachNestedDialectContent(): void
    {
        foreach (['[see [^a]]{.c}', '^[see [^a]]'] as $input) {
            $source = $input . "\n\n[^a]: note\n";
            self::assertSame(
                $source,
                Carve::importDocument($source, ...Opts::import(['from' => 'gfm', 'attributes' => true, 'inlineFootnotes' => true]))->source,
            );
        }
    }
}

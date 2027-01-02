<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Test\Support\Linearity;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownGfmEscapes7216Test extends TestCase
{
    private static function markdown(string $source): string
    {
        return Carve::writeTo('markdown', Carve::parse($source));
    }

    private static function checkReadback(string $source): void
    {
        $readback = Carve::importDocument(self::markdown($source), ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame(Carve::render($source), Carve::render(Opts::doc($readback)), $source);
    }

    public function testReportedExamples(): void
    {
        self::assertSame("| <code>a&#92;&#124;b</code> | z |\n| --- | --- |\n", self::markdown('|= `a\\|b` |= z |'));
        self::assertSame("*x*\\_y\nz\\_ w\n", self::markdown("/x/_y\nz_ w"));
        self::checkReadback('|= `a\\|b` |= z |');
        self::checkReadback("/x/_y\nz_ w");
    }

    public function testThousandTableAndUnderscoreVariants(): void
    {
        $left = ['a', 'word', '3', 'é', 'x_', 'x*', 'x~', 'x.', 'q!', 'long'];
        $right = ['b', 'tail', '4', 'é', '_x', '*x', '~x', '.x', '!q', 'end'];
        $tableCells = [
            static fn (string $value): string => "|= `{$value}` |= z |",
            static fn (string $value): string => "|= z |= `{$value}` |",
            static fn (string $value): string => "|= h |= z |\n| `{$value}` | q |",
            static fn (string $value): string => "|= h |= z |\n| q | `{$value}` |",
            static fn (string $value): string => "|= h |= z |= q |\n| q | `{$value}` | r |",
        ];
        $underscoreTexts = [
            static fn (string $a, string $b): string => "/x/_{$a}\n{$b}_ w",
            static fn (string $a, string $b): string => "lead /x/_{$a}\n{$b}_ w",
            static fn (string $a, string $b): string => "/x/_{$a}\n{$b}_ w tail",
            static fn (string $a, string $b): string => "{*x*}_{$a}\n{$b}_ w",
            static fn (string $a, string $b): string => "> /x/_{$a}\n> {$b}_ w",
        ];
        $checked = 0;
        foreach ($left as $a) {
            foreach ($right as $b) {
                foreach ($tableCells as $cell) {
                    self::checkReadback($cell("{$a}\\|{$b}"));
                    $checked++;
                }
                foreach ($underscoreTexts as $text) {
                    self::checkReadback($text($a, $b));
                    $checked++;
                }
            }
        }
        self::assertSame(1000, $checked);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function splitOrJoined(): array
    {
        return [
            'a pipe behind a backslash' => [
                "|= R |= M |\n| `a\\|b` | c |",
                "| R | M |\n| --- | --- |\n| <code>a&#92;&#124;b</code> | c |\n",
            ],
            'brackets of a literal in a link' => ['See [use !`[id]` in](g.md).', "See [use \\[id\\] in](g.md).\n"],
            'two code spans' => ['P `A`{.key}`B`{.key}.', "P `A`<code>B</code>.\n"],
            'two code spans around nothing' => ['P `a`[]{.x}{%c%}[[`b`]{.x}]{.y}', "P `a`<code>b</code>\n"],
            'a literal backtick' => ['P \\``C`', "P \\``C`\n"],
            'two strong spans' => ['C [*old*]{.old}[*new*]{.new}.', "C **old**<strong>new</strong>.\n"],
            'marks at the edges of spans' => [
                '*a*[*b* c]{.x}[{-d-}]{.y}{-e-}',
                "**a**<strong>b</strong> c~~d~~<del class=\"critic-delete\">e</del>\n",
            ],
            'punctuation at the start of a span' => ['a[*"b"*]{.x}', "a<strong>“b”</strong>\n"],
        ];
    }

    #[DataProvider('splitOrJoined')]
    public function testInlinesStayApart(string $source, string $written): void
    {
        self::assertSame($written, self::markdown($source));
    }

    public function testALongParagraphExportsInLinearTime(): void
    {
        $export = static function (int $spans): callable {
            $tree = Carve::parse(str_repeat(str_repeat('word ', 48) . '*b* ', $spans) . "\n");

            return static fn () => (new MarkdownExporter())->export($tree);
        };

        self::assertLessThanOrEqual(Linearity::LIMIT, Linearity::excess($export(1000), $export(8000), 8, 1));
    }

    public function testCodeElementsReadBackAsCode(): void
    {
        self::checkReadback("|= R |= M |\n| `a\\|b` `x \\| y` | c |");
        self::checkReadback("|= `X` |= `a@b\\|c` |\n| `a\\\\|b` | `X` `a\\|b` |");
        $import = static fn (string $input): string => Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source;
        self::assertSame("|= `X` |= `a\\|b` |\n", $import("| <code>X</code> | `a\\\\|b` |\n|-|-|\n"));
        self::checkReadback("|= `a\\|b` |= `c\f\\|d` |");
        foreach (['\<code>x</code>', '<code>x<!---->y</code>', '<code><!----></code>'] as $raw) {
            self::assertStringContainsString('`</code>`{=html}', $import($raw . "\n"));
        }
        self::assertSame("`x`{%%}`<br>`{=html}\n", $import("<code>x</code><br>\n"));
        self::assertSame(
            "`<code>`{=html}x{^2^}`</code>`{=html} `<code>`{=html}x`<br>`{=html}`</code>`{=html} `<code>`{=html}`</code>`{=html}\n",
            Carve::importDocument(
                "<code>x^2^</code> <code>x<br></code> <code></code>\n",
                ...Opts::import(['from' => 'gfm', 'superscript' => true]),
            )->source,
        );
    }

    public function testAFormulaIsWrittenAsItIs(): void
    {
        self::assertSame("\$x < y\$ \$a & b\$ \$a<{}b c>d\$\n", self::markdown('$`x < y` $`a & b` $`a<b c>d`'));
        $json = str_replace('xQ', 'x\n\n* y', Carve::encodeTree(Carve::parse('$`xQ`')));
        self::assertSame("\$x * y\$\n", (new MarkdownExporter())->export(Carve::decodeTree($json))->output);
        self::assertSame("\$a % b\n{}> c > d\$\n", self::markdown("\$`a % b\n> c\n> d`"));
        self::assertSame("\$a > b - c\n-d\$\n", self::markdown("\$`a\n> b\n- c\n-d`"));
    }

    public function testAFencedDisplayFormulaStaysOffTheLineOfItsOpeningFence(): void
    {
        self::assertSame("\$\$\n{}- a + b\n\$\$\n", self::markdown("\$\$`\n- a\n+ b\n`"));
        self::assertSame("\$\$\na = b\n\$\$\n", self::markdown("\$\$`\na = b\n`"));
        self::assertSame("\$\$\nx - a\n\$\$\n", self::markdown("\$\$`x\n- a\n`"));
        self::assertSame("\$\$\nx\ny\n\$\$\n", self::markdown("\$\$`x\ny\n`"));
    }

    public function testALongRunInAFormulaDropsNothing(): void
    {
        $run = 1_000_001;
        $letters = str_repeat('a', $run);
        $values = [
            'x' . str_repeat("\n", $run) . '* y' => '$x * y$',
            "x\n" . str_repeat(' ', $run) . 'y' => "\$x\ny\$",
            '%' . $letters . "\n- y" => '$%' . $letters . "\n{}- y\$",
            '%' . $letters => '$%' . $letters . '$',
        ];
        foreach ($values as $value => $expected) {
            $json = str_replace('"xQ"', (string)json_encode($value), Carve::encodeTree(Carve::parse('$`xQ`')));
            $written = (new MarkdownExporter())->export(Carve::decodeTree($json))->output;
            self::assertTrue($expected . "\n" === $written, substr($value, 0, 2) . ': ' . strlen($written) . ' bytes');
        }
    }
}

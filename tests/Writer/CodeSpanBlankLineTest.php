<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-016, C2-W-117: a blank line ends the block, so a code span is written with a space for each of its line feeds and
 * the value is reported.
 */
final class CodeSpanBlankLineTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function values(): array
    {
        return [
            'empty line' => ["a\n\nb", '`a  b`'],
            'line of a space' => ["a\n \nb", '`a   b`'],
            'line of a tab' => ["a\n\t\nb", "`a \t b`"],
            'line of a carriage return' => ["a\n\r\nb", "`a \r b`"],
            'two empty lines' => ["a\n\n\nb", '`a   b`'],
            'value starting with a line feed' => ["\n\nb", '`  b`'],
            'value of line feeds' => ["\n\n", '`  `'],
            'space before the blank line' => ["a \n\nb", '`a   b`'],
            'line feeds beside no blank line' => ["a\nb\n\nc\nd", "`a\nb  c\nd`"],
            'comment line behind it' => ["a\n\n%% x\nb", "`a  %% x\nb`"],
            'fence between two' => ["a\n\n```\n\nb", '`a  ```  b`'],
            'joined line that reads as a row' => ["a\n|x\n\ny|\nz", "`a |x  y|\nz`"],
            'joined line that reads as a row at the end' => ["a\n|x\n\ny|", "`a\n|x  y|`"],
            'row without a blank line' => ["a\n|x|\nz", "`a |x|\nz`"],
            'joined line that opens a div at the end' => ["a\n:::\n\ny", '`a :::  y`'],
            'joined line that opens a div in front of a line' => ["a\n:::\n\ny\nz", "`a :::  y\nz`"],
            'join that completes a row on the line before' => ["a\n|x\n||\nz", "`a\n|x || z`"],
            'line behind a row that ends in a backtick' => ["a\ny|\n|x|\n`", "``a\ny| |x|\n` ``"],
            'backtick at both ends' => ["`\n\nb`", '`` `  b` ``'],
        ];
    }

    #[DataProvider('values')]
    public function testBlankLineIsWrittenAsSpaces(string $value, string $span): void
    {
        $tree = new Document([new Paragraph([new Text('x '), new Code($value)]), new Paragraph([new Text('same')])]);
        [$source, $losses] = $this->written($tree);

        $this->assertSame("x $span\n\nsame\n", $source);
        $this->assertSame(['field-unspellable /children/0/children/1/value'], $losses);
        $back = Carve::parse($source)->children[0];
        $this->assertInstanceOf(Paragraph::class, $back);
        $this->assertInstanceOf(Code::class, $back->children[1]);
        $this->assertCount(2, $back->children);
    }

    /**
     * @return array<string, array{0: \MarkupCarve\Carve\Ast\Node, 1: string, 2: array<string>}>
     */
    public static function places(): array
    {
        $code = static fn (string $value = "a\n\nb"): Code => new Code($value);
        $value = 'field-unspellable /children/0/children/0/children/0/value';

        return [
            'heading' => [new Heading([$code()], 1), "= `a  b`\n", ['field-unspellable /children/0/children/0/value']],
            'quote' => [new BlockQuote([new Paragraph([$code()])]), "> `a  b`\n", [$value]],
            'mark' => [new Paragraph([new Strong([$code()])]), "*`a  b`*\n", [$value]],
            'line block' => [new LineBlock([new Line([$code()])]), "::: |\n`a  b`\n:::\n", [$value]],
            'line block with a line feed that stays' => [
                new LineBlock([new Line([$code("a\n\nb\nc")])]),
                "::: |\n`a  b\nc`\n:::\n",
                ['structure-unspellable /children/0/children/0/children/0'],
            ],
            'adjacent spans in a line block with another line feed' => [
                new LineBlock([new Line([$code(), $code("c\nd")])]),
                "::: |\n`a  bc\nd`\n:::\n",
                ['structure-unspellable /children/0/children/0/children/0', 'structure-unspellable /children/0/children/0/children/1'],
            ],
            'adjacent spans' => [
                new Paragraph([$code(), new Code('c')]),
                "`a  bc`\n",
                ['field-unspellable /children/0/children/0/value', 'structure-unspellable /children/0/children/1'],
            ],
            'blank line across adjacent spans' => [
                new Paragraph([$code("a\n"), $code("\nb")]),
                "`a  b`\n",
                ['structure-unspellable /children/0/children/1'],
            ],
            'table row in a math span' => [
                new Paragraph([new Math(false, "a\n|x|\nb")]),
                "$`a\n|x|\nb`\n",
                ['field-unspellable /children/0/children/0/value'],
            ],
            'math span' => [
                new Paragraph([new Math(false, "a\n\nb")]),
                "$`a\n\nb`\n",
                ['structure-unspellable /children/0/children/0'],
            ],
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $block
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('places')]
    public function testPlaceOfTheSpan(Node $block, string $source, array $losses): void
    {
        $this->assertSame([$source, $losses], $this->written(new Document([$block])));
    }

    /**
     * C2-I-021: code must not become raw content through the text behind it.
     */
    #[DataProvider('joinedValues')]
    public function testRawSuffixBehindTheSpanStaysText(string $value, string $span): void
    {
        [$source, $losses] = $this->written(new Document([new Paragraph([new Code($value), new Text('{=html} t')])]));

        $this->assertSame("$span\\{=html} t\n", $source);
        $this->assertSame(['field-unspellable /children/0/children/0/value'], $losses);
        $back = Carve::parse($source)->children[0];
        $this->assertInstanceOf(Paragraph::class, $back);
        $this->assertInstanceOf(Code::class, $back->children[0]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function joinedValues(): array
    {
        return ['blank line' => ["<b>\n\nx", '`<b>  x`'], 'table row' => ["<b>\n|x|\nz", "`<b> |x|\nz`"]];
    }

    public function testHtmlImportReportsTheValue(): void
    {
        $result = Carve::importDocument("<p><code>a\n\nb</code></p>");

        $this->assertSame("`a  b`\n", $result->source);
        $this->assertSame(['field-unspellable /children/0/children/0/value'], $this->losses($result->diagnostics));
    }

    /**
     * @return array{0: string, 1: array<string>}
     */
    private function written(Document $tree): array
    {
        $result = Carve::writeWithDiagnostics($tree);

        return [$result->source, $this->losses($result->diagnostics)];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string>
     */
    private function losses(array $entries): array
    {
        return array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $entries);
    }
}

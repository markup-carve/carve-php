<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-038: a `<br>` in a cell without blocks is a hard break, which the writer spells with a continuation row (carve#8724).
 */
final class HtmlCellLineBreaksTest extends TestCase
{
    /**
     * @var string
     */
    private const SPACE = 'import-whitespace-normalized';

    /**
     * @param string $cells
     * @param string $source
     * @param list<string> $codes
     */
    #[DataProvider('cells')]
    public function testImports(string $cells, string $source, array $codes): void
    {
        $result = Carve::importDocument('<table><tr>' . $cells . '</tr></table>');

        self::assertSame($source, $result->source);
        self::assertSame($codes, array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result->diagnostics));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function cells(): iterable
    {
        yield 'two cells' => ['<td>a<br>b<br>c</td><td>x<br>y</td>', "| a\\ | x\\ |\n+ b\\ | y |\n+ c | |\n", []];
        yield 'header cell' => ['<th>a<br>b</th>', "|= a\\ |\n+ b |\n", []];
        yield 'two breaks in a row' => ['<td>a<br><br>b</td>', "| a\\ |\n+ \\ |\n+ b |\n", []];
        yield 'between marks' => ['<td><b>a</b><br><i>b</i></td>', "| *a*\\ |\n+ /b/ |\n", []];
        yield 'inside a mark' => ['<td><b>a<br>b</b></td>', "| *a*\\ |\n+ *b* |\n", ['structure-unspellable']];
        yield 'line feed behind the break' => ["<td>a<br>\nb</td>", "| a\\ |\n+ b |\n", [self::SPACE]];
        yield 'line feed before the break' => ["<td>a\n<br>b</td>", "| a\\ |\n+ b |\n", [self::SPACE]];
        yield 'line feed' => ["<td>a\nb</td>", "| a b |\n", [self::SPACE]];
        yield 'line feed and break' => ["<td>a\nb<br>c</td>", "| a b\\ |\n+ c |\n", [self::SPACE]];
        yield 'break at the start' => ['<td><br>a</td>', "| a |\n", [self::SPACE]];
        yield 'break at the end' => ['<td>a<br></td>', "| a |\n", [self::SPACE]];
        yield 'only a break' => ['<td><br></td>', "| |\n", [self::SPACE]];
        yield 'inside a block' => ['<td><p>a<br>b</p></td>', "| a b |\n", ['structure-unspellable']];
    }

    public function testBbcodeKeepsACellBreakAsASpace(): void
    {
        $result = Carve::importDocument("[table][tr][td]a\nb[/td][/tr][/table]", ...Opts::import(['from' => 'bbcode']));

        self::assertSame("| a b |\n", $result->source);
    }
}

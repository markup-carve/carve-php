<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The cells of a list table with and without `carve.listTable`, and refused autolinks (carve#8736).
 */
final class SharedCases8736Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function tables(): array
    {
        return [
            'a list table in a cell' => [
                "::: list-table\n- - ::: list-table\n    - - a\n      - b\n    :::\n:::\n",
                "|  |\n| --- |\n| a b |\n",
            ],
            'the caption of a list table in a cell' => [
                "::: list-table\n- - ::: list-table \"Cap\"\n    - - a\n      - b\n    :::\n:::\n",
                "|  |\n| --- |\n| a b Cap |\n",
            ],
            'the notes of the cells before those of the caption' => [
                "::: list-table \"C ^[one]\"\n- - ^[two]\n:::\n",
                "|  |\n| --- |\n| [^1] |\n\nC [^2]\n\n[^1]: two\n[^2]: one\n",
            ],
            'a line block in a cell' => [
                "::: list-table\n- - ::: |\n    a\n    b\n    :::\n:::\n",
                "|  |\n| --- |\n| a<br>b |\n",
            ],
        ];
    }

    #[DataProvider('tables')]
    public function testAListTableIsTheSameWithAndWithoutTheExtension(string $source, string $expected): void
    {
        foreach ([[], ['extensions' => Opts::standard('carve.listTable')]] as $options) {
            $tree = Carve::parse($source, Opts::of($options));
            self::assertSame($expected, Carve::writeTo('markdown', $tree, Opts::of($options)));
        }
    }

    public function testALineBlockOutsideACellKeepsItsLines(): void
    {
        self::assertSame("a\\\nb\n", Carve::writeTo('markdown', Carve::parse("::: |\na\nb\n:::\n")));
    }

    public function testACaptionInACellIsReportedAsFlattened(): void
    {
        $tree = Carve::parse("::: list-table\n- - ::: list-table \"Cap\"\n    - - a\n    :::\n:::\n");
        self::assertSame(['markdown-caption-flattened'], (new MarkdownExporter())->export($tree)->codes());
    }

    #[TestWith(['gone'])]
    #[TestWith(['nested'])]
    public function testAnUnresolvedSnippetInAListTableIsReportedOnce(string $name): void
    {
        $use = '{{ $' . $name . ' }}';
        $source = '{$nested}: {{ $gone }}' . "\n\n::: list-table\n- - $use\n  - $use\n:::\n\n$use\n";
        $options = Opts::of(['extensions' => Opts::standard('carve.listTable')]);
        $tree = Carve::parse($source, $options);
        $expected = array_fill(0, 3, 'snippet-unresolved');
        foreach ([new MarkdownExporter(), new PlainTextExporter(), new AnsiExporter()] as $exporter) {
            self::assertSame($expected, $exporter->export($tree, $options)->codes(), $exporter::class);
        }
        $rendered = Carve::renderWithDiagnostics($source, $options)->diagnostics;
        self::assertSame($expected, array_values(array_filter(
            array_map(static fn (Diagnostic $entry): string => $entry->code->value, $rendered),
            static fn (string $code): bool => $code === 'snippet-unresolved',
        )));
    }

    /**
     * C2-H-163: under `comment` a refused autolink is its visible text.
     */
    public function testARefusedAutolinkIsTextUnderTheCommentProfile(): void
    {
        $options = Opts::of(['profile' => 'comment']);
        $tree = Carve::parse("a <javascript:1> b\n");
        $markdown = (new MarkdownExporter())->export($tree, $options);
        self::assertSame("a javascript:1 b\n", $markdown->output);
        self::assertSame(['destination-denied'], $markdown->codes());
        $ansi = (new AnsiExporter())->export($tree, $options);
        self::assertSame("a javascript:1 b\n", $ansi->output);
        self::assertSame(['destination-denied'], $ansi->codes());
    }
}

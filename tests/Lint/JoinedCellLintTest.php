<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A row that a continuation row joined has no position (C2-A-158), but its source is still text (C2-W-107): the line
 * rules read its lines (C2-W-157) and the text rules each of its pieces (C2-W-140).
 */
final class JoinedCellLintTest extends TestCase
{
    /**
     * @return array<string, array{string, list<array{string, string|null, int, int}>, string}>
     */
    public static function sources(): array
    {
        $row = '/children/0/children/0/children/0';
        $cell = $row . '/children/0/children/0';

        return [
            'a tag in the row' => ["|<x>|\n+x|", [['bare-html-tag', $row, 1, 4]], "| \\<x> |\n+ x |\n"],
            'a tag in the second column' => ["||<x>|\n+|x|", [['bare-html-tag', $row, 2, 5]], "| | \\<x> |\n+ | x |\n"],
            'a tag in the continuation' => ["|x|\n+<x>|", [['bare-html-tag', $row, 5, 8]], "| x |\n+ \\<x> |\n"],
            'a pair in the row' => [
                "|**x**|\n+x|",
                [['markdown-strong-double-star', $cell, 1, 6]],
                "| \\*\\*x** |\n+ x |\n",
            ],
            'a pair in the continuation' => [
                "|x|\n+**x**|",
                [['markdown-strong-double-star', $cell, 5, 10]],
                "| x |\n+ \\*\\*x** |\n",
            ],
            'a pair in the third piece' => [
                "|x|\n+y|\n+**x**|",
                [['markdown-strong-double-star', $cell, 9, 14]],
                "| x |\n+ y |\n+ \\*\\*x** |\n",
            ],
            'a tag in a header row of a body' => [
                "{body-rows=1 body-header-rows=1}\n|<x>|\n+y|\n|z|",
                [['bare-html-tag', $row, 34, 37]],
                "{body-rows=1 body-header-rows=1}\n| \\<x> |\n+ y |\n| z |\n",
            ],
            'a pair split over two pieces is none' => ["|**x|\n+x**|", [], "| **x |\n+ x** |\n"],
            'a tag in a quoted row' => [
                "> |<x>|\n> +x|",
                [['bare-html-tag', '/children/0/children/0/children/0/children/0', 3, 6]],
                "> | \\<x> |\n> + x |\n",
            ],
            'a tag behind an attribute line' => [
                "{#t}\n|<x>|\n+x|",
                [['bare-html-tag', $row, 6, 9]],
                "{#t}\n| \\<x> |\n+ x |\n",
            ],
            'an escaped tag' => ["|\\<x>|\n+x|", [], "| \\<x> |\n+ x |\n"],
        ];
    }

    /**
     * @param string $source
     * @param list<array{string, string|null, int, int}> $expected
     * @param string $formatted
     */
    #[DataProvider('sources')]
    public function testLintAndFormatReadTheJoinedRow(string $source, array $expected, string $formatted): void
    {
        self::assertSame($expected, self::entries(Carve::lint($source)));
        self::assertSame($expected, self::entries(Carve::lint(Carve::prepareLint($source))));
        self::assertSame($formatted, Carve::format($source));
        self::assertSame($formatted, Carve::format($formatted));
        self::assertSame([], Carve::lint($formatted));
    }

    public function testAnEmphasisMarkerBeforeAttributesReadsAsInAnOrdinaryRow(): void
    {
        self::assertSame(self::entries(Carve::lint('|~{v}|')), self::entries(Carve::lint("|~{v}|\n+x|")));
        self::assertSame("| \\~{v} |\n+ x |\n", Carve::format("|~{v}|\n+x|"));
        self::assertSame("| \\~{v} |\n+ x |\n", Carve::format("| \\~{v} |\n+ x |\n"));
    }

    /**
     * A claim below the row rebuilds it, and the row keeps its layout entry.
     */
    public function testAClaimInTheRowHidesNoFinding(): void
    {
        $options = new Options(extensions: [Name::Spoiler]);
        $row = '/children/0/children/0/children/0';
        foreach (
            [
                ["|:spoiler[z]|\n+<x>|", [['bare-html-tag', $row, 15, 18]]],
                ["|<x>|\n+:spoiler[z]|", [['bare-html-tag', $row, 1, 4]]],
                ["|a|\n|:spoiler[z]|\n+<x>|", [['bare-html-tag', '/children/0/children/0/children/1', 19, 22]]],
            ] as [$source, $expected]
        ) {
            self::assertSame($expected, self::entries(Carve::lint($source, $options)));
            self::assertSame($expected, self::entries(Carve::lint(Carve::prepareLint($source, $options))));
        }
    }

    public function testTheRowOfADelimitedTableIsNoJoinedRow(): void
    {
        $source = "{table}\n```csv\n|<x>|\n+x|\n```\n\n| \\<x> |\n+ x |\n";

        self::assertSame($source, Carve::format(str_replace('\\<', '<', $source)));
    }

    public function testACommentBetweenTheRowsIsNoLineOfTheRow(): void
    {
        $source = "|x|\n%% <x>\n+x|";

        self::assertSame(
            [['comment-splits-table-row', '/children/0/children/0/children/0', 4, 10]],
            self::entries(Carve::lint($source)),
        );
        self::assertSame("| x |\n+ x |\n%% <x>\n+ |\n", Carve::format($source));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{string, string|null, int|null, int|null}>
     */
    private static function entries(array $diagnostics): array
    {
        return array_values(array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->path, $d->range?->startOffset, $d->range?->endOffset],
            $diagnostics,
        ));
    }
}

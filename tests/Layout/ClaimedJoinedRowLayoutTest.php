<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Layout;

use Closure;
use MarkupCarve\Carve\Ast\DistinctNodes;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * A joined table row has no position (C2-A-158), so its layout entry follows the row when a claim rebuilds it.
 */
final class ClaimedJoinedRowLayoutTest extends TestCase
{
    public function testARowRebuiltByAClaimBelowItKeepsItsEntry(): void
    {
        $source = "|a|\n+b|\n|:spoiler[z]|\n+d|\n+e|\n";

        self::assertSame([[0, 7, 1], [8, 29, 2]], self::rows($source, new Options(extensions: [Name::Spoiler])));
    }

    public function testRowsAClaimReordersKeepTheirOwnEntries(): void
    {
        foreach ([false, true] as $rebuilt) {
            $options = new Options(extensions: [self::reversed($rebuilt)]);
            self::assertSame([[18, 29, 2], [10, 17, 1]], self::rows("::: item\n\n|a|\n+b|\n|c|\n+d|\n+e|\n:::\n", $options));
        }
    }

    /**
     * The copied text of a joined cell has no position and is another object, so its row is found by the text.
     */
    public function testACopiedTableKeepsTheEntriesOfItsJoinedRow(): void
    {
        $copied = self::changed(static fn (Table $table): Node => (new DistinctNodes())->copy($table));
        $source = "::: item\n\n|a|\n+b|\n:::\n";
        $expected = self::entries($source, new Options(extensions: [self::changed(static fn (Table $table): Node => $table)]));
        self::assertSame([[10, 17, 1]], self::rows($source, new Options(extensions: [$copied])));
        self::assertSame($expected, self::entries($source, new Options(extensions: [$copied])));
    }

    public function testCopiedRowsWithOneTextStayWithoutAnEntry(): void
    {
        $copied = self::changed(static fn (Table $table): Node => (new DistinctNodes())->copy($table));
        self::assertSame([], self::rows("::: item\n\n|a|\n+b|\n|a|\n+b|\n:::\n", new Options(extensions: [$copied])));
    }

    public function testARowWhoseCellsAClaimSwapsKeepsItsEntry(): void
    {
        $swapped = self::changed(self::inRows(static function (array $cells): array {
            [$cells[0], $cells[1]] = [$cells[1], $cells[0]];

            return $cells;
        }));
        $source = "::: item\n\n|a|x|z|\n+ | |y|\n|b|c|d|\n+ | |e|\n+ | |f|\n:::\n";
        self::assertSame([[10, 25, 1], [26, 49, 2]], self::rows($source, new Options(extensions: [$swapped])));
    }

    /**
     * A row that took one cell from another row stays the row most of its cells are from.
     */
    public function testARowWithOneForeignCellKeepsItsOwnEntry(): void
    {
        $taken = null;
        $mixed = self::changed(self::inRows(static function (array $cells) use (&$taken): array {
            [$cells[0], $taken] = [$taken ?? $cells[0], $cells[0]];

            return $cells;
        }));
        $source = "::: item\n\n|a|x|z|\n+ | |y|\n|b|c|d|\n+ | |e|\n+ | |f|\n:::\n";
        self::assertSame([[10, 25, 1], [26, 49, 2]], self::rows($source, new Options(extensions: [$mixed])));
    }

    /**
     * The row of a CSV table has no position either, and no entry.
     */
    public function testARowOfACsvTableTakesNoEntryOfARowWithItsText(): void
    {
        $plain = "|a|x|\n+b|y|\n\n{table}\n```csv\na b,x y\n```\n";
        $claimed = $plain . "\n:spoiler[z]\n";
        self::assertSame([[0, 11, 1]], self::rows($plain, new Options()));
        self::assertSame([[0, 11, 1]], self::rows($claimed, new Options(extensions: [Name::Spoiler])));
    }

    /**
     * A cell counts once for its row, however many inlines it has.
     */
    public function testAForeignCellWithManyInlinesDoesNotTakeOverItsRow(): void
    {
        $taken = null;
        $mixed = self::changed(self::inRows(static function (array $cells) use (&$taken): array {
            [$cells[2], $taken] = [$taken ?? $cells[2], $cells[2]];

            return $cells;
        }));
        $source = "::: item\n\n|a|x|z *a* q *r*|\n+ | |y|\n|b|c|d|\n+ | |e|\n+ | |f|\n:::\n";
        self::assertSame([[10, 35, 1], [36, 59, 2]], self::rows($source, new Options(extensions: [$mixed])));
    }

    /**
     * A wrap names a child of the paragraph, which is another one once a claim takes the first away.
     */
    public function testACellThatLostAnInlineHasNoWrapOfAnother(): void
    {
        foreach ([false, true] as $copy) {
            $cut = self::changed(self::inRows(static function (array $cells) use ($copy): array {
                $paragraph = $cells[0]->children[0];
                $cell = $cells[0]->withChildren([$paragraph->withChildren(array_slice($paragraph->children, 1))]);

                return [$copy ? (new DistinctNodes())->copy($cell) : $cell];
            }));
            $entries = self::entries("::: item\n\n|`c` a|\n+b|\n:::\n", new Options(extensions: [$cut]));
            self::assertStringNotContainsString('children\/1"', $entries);
        }
    }

    public function testACopiedRowWithSwappedCellsKeepsItsEntry(): void
    {
        $turned = self::changed(static function (Table $table): Node {
            $table = (new DistinctNodes())->copy($table);
            self::assertInstanceOf(Table::class, $table);

            return self::inRows(array_reverse(...))($table);
        });
        $options = new Options(extensions: [$turned]);
        self::assertSame([[10, 21, 1]], self::rows("::: item\n\n|a|x|\n+b|y|\n:::\n", $options));
        self::assertSame([], self::rows("::: item\n\n|a|x|\n+b|y|\n|x|a|\n+y|b|\n:::\n", $options));
    }

    /**
     * @param \Closure(array<\MarkupCarve\Carve\Ast\Node\TableCell>): array<\MarkupCarve\Carve\Ast\Node\TableCell> $change
     *
     * @return \Closure(\MarkupCarve\Carve\Ast\Node\Table): \MarkupCarve\Carve\Ast\Node
     */
    private static function inRows(Closure $change): Closure
    {
        return static function (Table $table) use ($change): Node {
            $body = $table->children[0];
            self::assertInstanceOf(TableBody::class, $body);
            $rows = array_map(static fn (TableRow $row): TableRow => $row->withChildren($change($row->children)), $body->children);

            return $table->withChildren([$body->withChildren($rows)]);
        };
    }

    /**
     * An extension that changes the table of its div.
     *
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Table): \MarkupCarve\Carve\Ast\Node $change
     */
    private static function changed(Closure $change): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'm.item',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'item'),
            transform: static function (Claim $claim) use ($change): BlockExtension {
                $div = $claim->typedNode();
                self::assertInstanceOf(Div::class, $div);
                self::assertInstanceOf(Table::class, $div->children[0]);
                $table = $change($div->children[0]);
                self::assertInstanceOf(Table::class, $table);

                return new BlockExtension(children: [$table], name: 'm.item', version: '1', fallback: [$table]);
            },
        );
    }

    private static function entries(string $source, Options $options): string
    {
        return json_encode(Carve::parseWithLayout($source, $options)->layout->jsonSerialize()['nodes'], JSON_THROW_ON_ERROR);
    }

    /**
     * An extension that turns the rows of its table around, as they are or as copies.
     */
    private static function reversed(bool $rebuilt): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'm.item',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'item'),
            transform: static function (Claim $claim) use ($rebuilt): BlockExtension {
                $div = $claim->typedNode();
                self::assertInstanceOf(Div::class, $div);
                $table = $div->children[0];
                self::assertInstanceOf(Table::class, $table);
                $body = $table->children[0];
                self::assertInstanceOf(TableBody::class, $body);
                $rows = array_map(
                    static fn (TableRow $row): TableRow => $rebuilt ? $row->withChildren($row->children) : $row,
                    array_reverse($body->children),
                );
                $turned = $table->withChildren([$body->withChildren($rows)]);

                return new BlockExtension(children: [$turned], name: 'm.item', version: '1', fallback: [$turned]);
            },
        );
    }

    /**
     * @return list<array{int, int, int}> The range and the continuation lines of each row entry.
     */
    private static function rows(string $source, Options $options): array
    {
        $rows = [];
        foreach (Carve::parseWithLayout($source, $options)->layout->jsonSerialize()['nodes'] as $node) {
            $entry = json_decode(json_encode($node, JSON_THROW_ON_ERROR), true);
            if (isset($entry['continuationLines'])) {
                $rows[] = [$entry['startOffset'], $entry['endOffset'], $entry['continuationLines']];
            }
        }

        return $rows;
    }
}

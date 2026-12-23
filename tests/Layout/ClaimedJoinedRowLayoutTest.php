<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Layout;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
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

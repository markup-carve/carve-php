<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\TableShape;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The table shape reads a readonly table as it reads the array form (#6658, stage W2f).
 */
final class ReadonlyTableShapeTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function tables(): array
    {
        return [
            'header and body' => ["|= a |= b |\n| 1 | 2 |\n"],
            'pipe in a cell' => ["| a `|` b | c |\n"],
            'blocks in a cell' => ["| - a | b |\n"],
            'spans' => ["| a | < |\n| ^ | b |\n"],
            'caption' => ["^ The caption\n| a |\n"],
        ];
    }

    #[DataProvider('tables')]
    public function testReadonlyAndArrayTablesHaveOneShape(string $source): void
    {
        $table = self::firstTable(Carve::parse($source));
        $this->assertNotNull($table);
        $shape = new TableShape(new NodeRead());
        $reads = self::arrayFormReads('table');

        $this->assertSame(is_array($reads) ? $reads[$this->dataName()] ?? null : null, self::facts($shape, $table));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\TableShape $shape
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $table
     *
     * @return array<string, mixed>
     */
    private static function facts(TableShape $shape, Node|array $table): array
    {
        $groups = $shape->groups($table);

        return [
            'delimited' => $shape->writesDelimited($table, null, false),
            'rows' => array_map(static fn (array $group): int => count($group[1]), $groups),
            'counts' => $shape->rowCounts($groups),
            'body' => array_map(get_object_vars(...), $shape->bodyFacts($table)),
            'keepsBodyKey' => $shape->keepsBodyKey($table),
            'bodyKeysUnspellable' => $shape->bodyKeysUnspellable($table),
            'pipeCannotSpell' => $shape->pipeCannotSpell($table),
            'allowsDelimited' => $shape->allowsDelimited($table),
            'hasSpanFields' => $shape->hasSpanFields($table),
        ];
    }

    private static function firstTable(Node $node): ?Table
    {
        if ($node instanceof Table) {
            return $node;
        }
        foreach ((new NodeRead())->childList($node) as $child) {
            $found = $child instanceof Node ? self::firstTable($child) : null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * What the deleted array form of the writer's input read here, from `tests/fixtures/writer/array-form-reads.json`.
     */
    private static function arrayFormReads(string $key): mixed
    {
        $reads = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/writer/array-form-reads.json'), true);

        return is_array($reads) ? $reads[$key] ?? null : null;
    }
}

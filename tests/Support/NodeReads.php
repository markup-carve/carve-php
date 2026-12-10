<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Writer\BraceBlock;
use MarkupCarve\Carve\Writer\NodeRead;

/**
 * The reads the `NodeRead*` tests make over a tree, in walk order. `tests/fixtures/writer/node-reads.json` holds what
 * the writer's former array form read for the same trees (#6658); the tests compare the readonly reads with it.
 */
final class NodeReads
{
    /**
     * @var array
     */
    private const FIELDS = ['value', 'spacing', 'dir', 'lang', 'level', 'tight', 'marker', 'caption', 'title'];

    /**
     * @var array
     */
    private const BLOCK_READS = [
        'markerKind', 'markerDelimiter', 'markerChar', 'markerStart', 'markerStyle', 'taskMark', 'isTask', 'classes',
        'hasId', 'sourceForm', 'sourceName', 'sourceBody', 'sourceTitle', 'sourceGroupLabel', 'endLine',
    ];

    /**
     * @var array
     */
    private const PLAN_READS = [
        'kind', 'glyph', 'smartKind', 'refForm', 'display', 'hasTask', 'hasRole', 'hasAttrs', 'attrId', 'attrClasses',
        'attrKeyValues', 'lang',
    ];

    /**
     * @var array
     */
    private const TABLE_READS = [
        'kind', 'header', 'span', 'colspan', 'rowspan', 'align', 'valign', 'width', 'rowHeadColumns', 'keyValues',
        'fieldNames',
    ];

    /**
     * The field and block reads of every node, through `children`.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return list<mixed>
     */
    public static function blocks(NodeRead $read, Node|array $node): array
    {
        $out = [self::value($read->kind($node))];
        foreach (self::FIELDS as $field) {
            $out[] = [$read->string($node, $field), $read->int($node, $field), $read->bool($node, $field), $read->has($node, $field)];
        }
        foreach (self::BLOCK_READS as $method) {
            $out[] = $read->{$method}($node);
        }
        $out[] = [$read->node($node, 'caption') === null, $read->nodes($node, 'title') === null];
        foreach ($read->children($node) ?? [] as $child) {
            $out[] = self::blocks($read, $child);
        }

        return $out;
    }

    /**
     * The plan reads and attribute blocks of every node, through every node list.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return list<mixed>
     */
    public static function plan(NodeRead $read, Node|array $node): array
    {
        $out = [];
        foreach (self::PLAN_READS as $method) {
            $out[] = self::value($read->{$method}($node));
        }
        $out[] = BraceBlock::of($node, [], $read);
        $out[] = BraceBlock::of($node, ['pipes' => true], $read);
        foreach ($read->nodeLists($node) as $slot => $list) {
            $out[] = $slot;
            foreach ($list as $index => $child) {
                $out[] = [$index, self::plan($read, $child)];
            }
        }

        return $out;
    }

    /**
     * The table reads of every node, through `columns` and `children`.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return list<mixed>
     */
    public static function tables(NodeRead $read, Node|array $node): array
    {
        $out = [];
        foreach (self::TABLE_READS as $method) {
            $out[] = self::value($read->{$method}($node));
        }
        foreach ($read->columns($node) as $column) {
            $out[] = self::tables($read, $column);
        }
        foreach ($read->childList($node) as $child) {
            $out[] = self::tables($read, $child);
        }

        return $out;
    }

    /**
     * What the former array form read, under `$key` of the fixture.
     */
    public static function recorded(string $key): mixed
    {
        $reads = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/writer/node-reads.json'), true, 4096);

        return is_array($reads) ? $reads[$key] ?? null : null;
    }

    private static function value(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}

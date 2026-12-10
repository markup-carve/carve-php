<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\RepairPlanner;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The repair planner's text walks visit a readonly tree as they visit the array form (#6658, stage W2f).
 */
final class ReadonlyTextWalkTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "Some *strong _and_ text* here\nwith [a link](/x) and `code`.\n\n- item *one*\n";

    public function testTextOrderAndLeavesMatchInBothForms(): void
    {
        $tree = Carve::parse(self::SOURCE);

        $this->assertSame(self::arrayFormReads('order'), self::order($tree));
        $this->assertNotSame([], self::order($tree));
        $this->assertSame(self::arrayFormReads('leaves'), self::leaves($tree));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $tree
     *
     * @return array<string, int>
     */
    private static function order(object|array $tree): array
    {
        $order = [];
        $args = [new NodeRead(), $tree, '', &$order];
        (new ReflectionMethod(RepairPlanner::class, 'textOrder'))->invokeArgs(null, $args);

        return $order;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $tree
     *
     * @return array{array<string, int>, array<string, string>}
     */
    private static function leaves(object|array $tree): array
    {
        $order = [];
        $leaves = [];
        $args = [new NodeRead(), $tree, '', '', &$order, &$leaves];
        (new ReflectionMethod(RepairPlanner::class, 'textLeaves'))->invokeArgs(null, $args);

        return [$order, $leaves];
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

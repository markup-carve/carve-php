<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\NodeSlotOrder;
use MarkupCarve\Carve\Ast\NodeType;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class NodeWalkerSlotCoverageTest extends TestCase
{
    public function testEveryPinnedSlotStartsWithADeclaredNodeProperty(): void
    {
        foreach (NodeSlotOrder::BY_KIND as $kind => $paths) {
            $type = NodeType::from($kind);
            $nodeClass = new ReflectionClass('MarkupCarve\\Carve\\Ast\\Generated\\' . $type->name);
            foreach ($paths as $path) {
                $property = explode('.', $path, 2)[0];
                self::assertTrue($nodeClass->hasProperty($property), $kind . '.' . $path);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Extensions;
use PHPUnit\Framework\TestCase;

final class ParsedSourceOwnership7408Test extends TestCase
{
    public function testOnlyOriginalParsedTreeRetainsSource(): void
    {
        $tree = Engine::parse("= A\n");
        self::assertStringContainsString('"pos"', Engine::encodeTree($tree));

        $clone = clone $tree;
        self::assertStringNotContainsString('"pos"', Engine::encodeTree($clone));

        $copy = Extensions::copy($tree);
        self::assertStringNotContainsString('"pos"', Engine::encodeTree($copy));

        $restored = unserialize(serialize($tree));
        self::assertStringNotContainsString('"pos"', Engine::encodeTree($restored));
        self::assertStringContainsString('"pos"', Engine::encodeTree($tree));
    }
}

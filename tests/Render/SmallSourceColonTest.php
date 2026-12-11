<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\SmallSource;
use PHPUnit\Framework\TestCase;

final class SmallSourceColonTest extends TestCase
{
    public function testColonOnlyLinesMatchFullRender(): void
    {
        foreach ([1, 2, 3, 4, 8, 2048] as $length) {
            foreach (['', "\n", " \n", "\n\n"] as $ending) {
                $source = str_repeat(':', $length) . $ending;
                self::assertSame(Engine::render($source), (new SmallSource())->render($source));
            }
        }
    }

    public function testStrictOpenFenceUsesTheParser(): void
    {
        foreach ([3, 4, 2048] as $length) {
            self::assertNull((new SmallSource())->render(str_repeat(':', $length) . "\n", true));
        }
    }
}

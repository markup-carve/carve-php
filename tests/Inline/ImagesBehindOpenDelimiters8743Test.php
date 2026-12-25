<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-118 with C2-I-074: images form behind lines that leave an image and a delimiter open, up to the depth limit and
 * past it (carve#8743).
 */
final class ImagesBehindOpenDelimiters8743Test extends TestCase
{
    #[TestWith([90, 91])]
    #[TestWith([135, 136])]
    #[TestWith([160, 161])]
    #[TestWith([180, 181])]
    #[TestWith([250, 200])]
    public function testTheImagesForm(int $groups, int $images): void
    {
        $source = str_repeat("![^[ %% ]\n![[^x][[ %% ]](u)]*x\n", $groups) . "![a %% b](v)\n";

        self::assertSame($images, substr_count(Carve::render($source), '<img '));
    }
}

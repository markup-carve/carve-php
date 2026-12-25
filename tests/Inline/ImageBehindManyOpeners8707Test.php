<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-074: an image behind many groups of lines that each leave an image opener open keeps its `%%` (carve#8707).
 */
final class ImageBehindManyOpeners8707Test extends TestCase
{
    #[TestWith([75])]
    #[TestWith([150])]
    #[TestWith([600])]
    public function testTheImageForms(int $groups): void
    {
        $source = str_repeat("![ %% ]\nx [k][ %%\ny []\n", $groups) . "x ![a %% [\ny %% ](u)\n";
        $html = '<p>' . str_repeat("![\nx [k][\ny []\n", $groups) . "x <img src=\"u\" alt=\"a %% [\ny %% \"></p>";

        self::assertSame($html, Carve::render($source));
    }
}

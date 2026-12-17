<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotLazyFence7517Test extends TestCase
{
    public function testLazyLineContinuesTheTaskParagraphAfterTheQuoteEnds(): void
    {
        $input = "- [ ] - > ```\n    code\n ```\n after\nlazy\n";
        $expected = "- [ ] - > ```\n        > ```\n\n  code\n  `\n  after\n  lazy`\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}

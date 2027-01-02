<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-237, C2-W-058: an include of a path that reads as a snippet name keeps its quotes.
 */
final class IncludePathQuotes0102Test extends TestCase
{
    #[TestWith(["{{ \"\$intro\" }}\n"])]
    #[TestWith(["{{ \$intro #x }}\n"])]
    #[TestWith(["{{ \$intro.crv }}\n"])]
    public function testTheDirectiveStaysAnInclude(string $source): void
    {
        self::assertSame($source, Carve::format($source));
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LineMarkerPair8557Test extends TestCase
{
    /**
     * carve#8557 (C2-W-069): the backslash of the list marker keeps the pair together, so the pair stays bare.
     */
    #[TestWith(["- *a\n  \\- b*\n  \\- c\n"])]
    #[TestWith(["- /a\n  \\- b/\n  \\- c\n"])]
    #[TestWith(["[^n]\n\n[^n]: *a\n  \\- b*\n  \\- c\n"])]
    public function testAPairThatOnlyAListMarkerBreaksStaysBare(string $source): void
    {
        $format = Carve::formatWithDiagnostics($source);
        $written = Carve::writeWithDiagnostics(Carve::parse($source));

        self::assertSame([$source, []], [$format->source, $format->diagnostics]);
        self::assertSame([$source, []], [$written->source, $written->diagnostics]);
    }
}

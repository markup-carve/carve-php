<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DelimitedFinalRecordTest extends TestCase
{
    public function testAnUnclosedEmptyFieldStillStartsARecord(): void
    {
        foreach (['csv', 'tsv'] as $language) {
            $open = "{table}\n```" . $language . "\n";
            $source = $open . '"';
            $formatted = Carve::formatWithDiagnostics($source);

            self::assertContains('delimited-table-malformed', $formatted->codes());
            self::assertSame($open . "\"\"\n```\n", $formatted->source);
            self::assertSame("<table>\n  <thead>\n    <tr><th scope=\"col\"></th></tr>\n  </thead>\n</table>", Carve::render($source));
            self::assertSame($open . "```\n", Carve::format($open));
        }
    }
}

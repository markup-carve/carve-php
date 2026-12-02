<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlWhitespaceSource6465Test extends TestCase
{
    public function testChangedTextOwnsLineEndingLossInsideContainers(): void
    {
        foreach (["<p>a \nb</p>", "<div><p>a \nb</p></div>", "<blockquote><p>a \nb</p></blockquote>", "<p><em>a \nb</em></p>"] as $html) {
            $entries = array_values(array_filter(
                Carve::importHtml($html)->diagnostics,
                static fn ($diagnostic): bool => $diagnostic->code === 'import-whitespace-normalized',
            ));
            self::assertCount(1, $entries, $html);
            $start = strpos($html, "a \nb");
            self::assertSame(['#text', $start, $start + 4], [
                $entries[0]->foreignType,
                $entries[0]->startOffset,
                $entries[0]->endOffset,
            ], $html);
        }
    }
}

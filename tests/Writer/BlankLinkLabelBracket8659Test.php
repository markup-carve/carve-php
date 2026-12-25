<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a text bracket before a caret at the end of link text keeps its backslash where the bare text opens a node on
 * it, or opens one elsewhere so that every bracket of the block takes a backslash.
 */
final class BlankLinkLabelBracket8659Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'link in a text note' => ['\\^[[x] [^](/u) [^b](/u)', '\\^[[x] \\[^](/u) [^b](/u)'],
            'link in a text note, no reference' => ['\\^[[x] y[^](/u) z', '\\^[[x] y\\[^](/u) z'],
            'reference in front of a link' => ['[\\][x[^](u)', '\\[][x\\[^](u)'],
            'reference in front of a link, only a caret' => ['[\\][[^](u)', '\\[][\\[^](u)'],
            'bare text that reads back' => ['[][x[^](u)', '[][x[^](u)'],
            'only the reported opener' => ['\\^[\\[[][^](/u)', '\\^[\\[[][^](/u)'],
        ];
    }

    #[DataProvider('sources')]
    public function testFormatsTheLabel(string $source, string $expected): void
    {
        $formatted = Carve::formatWithDiagnostics($source);

        self::assertSame($expected . "\n", $formatted->source);
        self::assertSame([], $formatted->diagnostics);
        self::assertSame($expected . "\n", Carve::format($expected));
        self::assertSame(Carve::render($source), Carve::render($expected));
    }
}

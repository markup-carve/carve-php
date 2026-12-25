<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-125 case eight: a link that no text note lets form takes a backslash at its caret, and the note stays open for the
 * lone caret link behind it, whose caret stays bare.
 */
final class PendingNoteCaret8648Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function trees(): iterable
    {
        yield 'a caret link between the note and the lone caret' => [
            self::text('^[a] ') . ',' . self::link('^b') . ',' . self::text(' ') . ',' . self::link('^') . ',' . self::text(' ')
                . ',{"type":"footnote_ref","namespace":"footnote","key":"[b"},' . self::text('](u)'),
            "^[a\\] [\\^b](u) [^](u) [^[b]](u)\n",
        ];

        yield 'the lone caret alone' => [
            self::text('^[a] ') . ',' . self::link('^'),
            "^[a\\] [^](u)\n",
        ];

        yield 'no lone caret' => [
            self::text('^[a] ') . ',' . self::link('^b'),
            "^\\[a] [\\^b](u)\n",
        ];
    }

    #[DataProvider('trees')]
    public function testTheNoteStaysOpen(string $children, string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[' . $children . ']}]}',
        ));

        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
    }

    private static function text(string $value): string
    {
        return '{"type":"text","value":"' . $value . '"}';
    }

    private static function link(string $value): string
    {
        return '{"type":"link","href":"u","children":[' . self::text($value) . ']}';
    }
}

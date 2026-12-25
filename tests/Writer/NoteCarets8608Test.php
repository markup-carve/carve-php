<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-089, C2-W-088: behind a text `^[` a caret pair keeps a backslash only where the text needs it.
 */
final class NoteCarets8608Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function forms(): array
    {
        return [
            // carve-php#7744
            'bracket in a code span' => ['^[[^ `]`](/u)', '^[[^ `]`](/u)'],
            'pair on a later line' => ["^[a\n[^[b]](/u)\nb", "^[a\n[^[b]](/u)\nb"],
            'span on a later line of an item' => ["- ^[a\n[^b [c]]{#i}", "- ^[a\n  [^b [c]]{#i}"],
            'closer behind a code span' => ['!^[^[[^ `]`][r]]', '!^[^[[^ `]`][r]]'],
            'alt text' => ["![%%^[a\n[^b [c]][] [^[b]](/u)", "![%%^[a\n[^b [c]][] [^[b]](/u)"],
            'outside a note' => ['[\\^b [c]](/u)', '[\\^b [c]](/u)'],
            'behind a closed note' => ['^[a] [\\^b [c]](/u)', '^[a] [\\^b [c]](/u)'],
            // carve#8608
            'second pair needs it' => ['^[a [\\^[b]](u) [\\^[b]](u) z', '^[a [^[b]](u) [\\^[b]](u) z'],
            'third pair needs it' => ['^[a [\\^b](u) [\\^[b]](/u) [\\^c](t)', '^[a [^b](u) [^[b]](/u) [\\^c](t)'],
            'bracket escaped in another item' => [
                "- [x\\]y](u)\n- ^[a [\\^[b]](/u) \\*t*",
                "- [x\\]y](u)\n- ^[a [^[b]](/u) \\*t*",
            ],
            'escaped closer of the note' => ['^[a\\] [\\^b](u) [^](u)', '^[a\\] [\\^b](u) [^](u)'],
            'raw text of a reference' => ["^[a [\\^[b]][r]\n\n[r]: /r", "^[a [\\^[b]][r]\n\n[r]: /r"],
            'escape in a code span' => ["^[a `[\\^x]`\n[\\^[b]](/u)", "^[a `[\\^x]`\n[^[b]](/u)"],
            'escape in a destination' => ['^[a [\\^[b]](a\\[c) z', '^[a [^[b]](a\\[c) z'],
            'escaped caret before a footnote reference' => ['\\^[^n][\\^]', '\\^[^n][\\^]'],
            'caption' => ["| a |\n^ ^[a [\\^[b]](u) [\\^[b]](u) z", "| a |\n^ ^[a [^[b]](u) [\\^[b]](u) z"],
        ];
    }

    #[DataProvider('forms')]
    public function testKeepsOnlyTheNeededBackslashes(string $input, string $expected): void
    {
        self::assertSame($expected . "\n", Carve::format($input . "\n"));
        self::assertSame($expected . "\n", Carve::format($expected . "\n"));
        self::assertSame(Carve::render($input), Carve::render($expected));
    }

    public function testDecidesEachParagraphAlone(): void
    {
        $inputs = ['^[a [\\^b](u) [\\^[b]](/u) [\\^c](t)', '^[a [\\^b](u)', '^[a [\\^[b]](u) [\\^[b]](u) z', '[\\^c](t)'];
        $expected = ['^[a [^b](u) [^[b]](/u) [\\^c](t)', '^[a [\\^b](u)', '^[a [^[b]](u) [\\^[b]](u) z', '[\\^c](t)'];

        self::assertSame(implode("\n\n", $expected) . "\n", Carve::format(implode("\n\n", $inputs) . "\n"));
    }

    public function testKeepsTheBracketsOfTextWithoutAPair(): void
    {
        $source = '^\\[\\/\\`[\\`\\[\\/\\[^\\]\\]][<]' . "\n";

        self::assertSame($source, Carve::format($source));
    }

    public function testKeepsTheEscapesOfAnAlignedTable(): void
    {
        $source = "| ^[a [\\^[b]](u) [\\^[b]](u) z | y |\n| x | z |\n";
        $lines = explode("\n", Carve::format($source, new Options(alignTables: true)));

        self::assertSame(strrpos($lines[0], '| y'), strrpos($lines[1], '| z'));
    }

    public function testReadsALongLeafWithoutKeepingItsBrackets(): void
    {
        $limit = (string)ini_get('memory_limit');
        $source = "^[a [\\^b](u)\n\n" . str_repeat(']', 600000) . "\n";
        memory_reset_peak_usage();
        $before = memory_get_usage(true);
        ini_set('memory_limit', (string)($before + 100 * 1024 * 1024));
        try {
            self::assertSame($source, Carve::format($source));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }
}

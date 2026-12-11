<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlLineBlockLossSource7373Test extends TestCase
{
    /**
     * The opening line-block carrier.
     *
     * @var string
     */
    private const OPEN = '<div class="line-block" data-carve-line-block="">';

    public function testChangedTextOwnsLineBlockLineEndingLoss(): void
    {
        $html = self::OPEN . "<p>a<picture> b </picture>\nc</p></div>";
        $result = Carve::importDocument($html);

        self::assertSame("::: |\na b\nc\n:::\n", $result->source);
        self::assertSame(['#text', 62, 65], self::whitespaceRange($html));
    }

    public function testSourceRangeAcrossLineBlockJoinsAndStanzas(): void
    {
        $joins = [['<picture>', '</picture>'], ['<!--x-->', '']];
        $leads = ['a', '', 'a b', 'x<br>a', 'ä'];
        $tails = [' b ', ' b  ', 'b ', " b\t", ' q b '];
        $afters = ["\nc", "\n"];

        for ($index = 0; $index < 1000; $index++) {
            [$open, $close] = $joins[$index % 2];
            $lead = $leads[intdiv($index, 2) % 5];
            $tail = $tails[intdiv($index, 10) % 5];
            $after = $afters[intdiv($index, 50) % 2];
            $shift = str_repeat('y', intdiv($index, 100) % 5);
            $stanza = intdiv($index, 500) === 1 ? '<p>z</p>' : '';
            $before = self::OPEN . $stanza . '<p>' . $shift . $lead . $open;
            $html = $before . $tail . $close . $after . '</p></div>';
            $end = strlen($before) + strlen($tail) + ($close === '' ? strlen($after) : 0);
            $ranges = [['#text', strlen($before), $end]];
            // carve#7411: a line feed that ends the stanza is removed at the text node that holds it (C2-M-018).
            if ($after === "\n") {
                $lineFeed = strlen($before) + strlen($tail) + strlen($close);
                $ranges[] = $close === '' ? $ranges[0] : ['#text', $lineFeed, $lineFeed + 1];
            }

            self::assertSame($ranges, self::whitespaceRanges($html), $html);
        }
    }

    /**
     * The range and foreign node type of the line-ending whitespace entry.
     *
     * @return array{string|null, int, int}
     */
    private static function whitespaceRange(string $html): array
    {
        $ranges = self::whitespaceRanges($html);
        self::assertCount(1, $ranges, $html);

        return $ranges[0];
    }

    /**
     * The ranges and foreign node types of every whitespace entry.
     *
     * @return array<array{string|null, int, int}>
     */
    private static function whitespaceRanges(string $html): array
    {
        $entries = array_values(array_filter(
            Carve::importDocument($html)->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-whitespace-normalized',
        ));

        return array_map(
            static fn ($entry): array => [$entry->foreignType, $entry->range?->startOffset, $entry->range?->endOffset],
            $entries,
        );
    }
}

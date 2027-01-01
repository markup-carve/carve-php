<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-049: an abbreviation is text in the source, so its definition takes no finding away from the text around it.
 */
final class AbbreviationTextRun8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function sources(): iterable
    {
        yield 'the abbreviation alone' => ['**HTML**', ['markdown-strong-double-star 0-8']];
        yield 'behind text' => ['**a HTML**', ['markdown-strong-double-star 0-10']];
        yield 'in front of text, in an item' => ['- x **HTML a**', ['markdown-strong-double-star 4-14']];
        yield 'over a line end' => ["**a\nHTML**", ['markdown-strong-double-star 0-10']];
        yield 'two tildes' => ['~~HTML~~', ['markdown-strikethrough-double-tilde 0-8']];
        yield 'no pair' => ['**HTML', []];
        yield 'a pair in the abbreviation text only' => ['HTML *b* HTML', []];
    }

    /**
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('sources')]
    public function testFindings(string $source, array $expected): void
    {
        self::assertSame($expected, $this->findings($source . "\n"));
        self::assertSame($expected, $this->findings($source . "\n\n*[HTML]: H\n"));
    }

    /**
     * @return list<string>
     */
    private function findings(string $source): array
    {
        return array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' '
                . $entry->range?->startOffset . '-' . $entry->range?->endOffset,
            array_values(Carve::lint($source)),
        );
    }
}

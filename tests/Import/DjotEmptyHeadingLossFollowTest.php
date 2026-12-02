<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotEmptyHeadingLossFollowTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function headings(): iterable
    {
        yield 'empty unresolved link' => [
            '# [][x]',
            "\n",
            [
                'An unresolved Djot reference loses its link element.',
                'Carve source cannot spell a heading node here',
            ],
        ];

        yield 'plain empty heading' => ['# ', "\n", ['Carve source cannot spell a heading node here']];

        yield 'quoted empty heading stays dropped' => [
            '> # [][x]',
            ">\n",
            ['An unresolved Djot reference loses its link element.'],
        ];

        yield 'empty document' => ['', "\n", []];
        yield 'blank document' => ['   ', "\n", []];
        yield 'reference definition only' => ['[x]: /u', "\n", []];
    }

    #[DataProvider('headings')]
    public function testTopLevelEmptyHeadingReportsItsLoss(string $input, string $source, array $messages): void
    {
        $result = Carve::importDocument($input, ['from' => 'djot']);

        self::assertSame($source, $result->source);
        self::assertSame($messages, array_map(static fn ($d): string => $d->message, $result->diagnostics));
    }

    public function testHeadingKeepsCarrierDiagnostics(): void
    {
        $result = Carve::importDocument("{data-carve-snippet=bad}\n# hi", ['from' => 'djot']);

        self::assertSame("= hi\n", $result->source);
        self::assertSame(
            ['Carrier data-carve-snippet ignored: a block use is read only from a paragraph'],
            array_map(static fn ($d): string => $d->message, $result->diagnostics),
        );
    }
}

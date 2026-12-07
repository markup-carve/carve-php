<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LinkTickFollowupsTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function ticketCases(): array
    {
        return [
            'carve-php#6744' => ['z ```a[\\`\\`a]()a``', "z `\\``a[\\``a]()a``\n"],
            'carve#7752 ruled spelling' => ["intro\n\n# [\\`a]()a` *b*", "intro\n\n= [\\`a]()a\\` *b*\n"],
        ];
    }

    #[DataProvider('ticketCases')]
    public function testTicketSpellingReadsBackAndStabilizes(string $input, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($input);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($expected, Carve::formatWithDiagnostics($expected)->source);
    }
}

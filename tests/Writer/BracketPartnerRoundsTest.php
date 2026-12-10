<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#5628: text brackets in the content of links past the inline depth cap (C2-I-118).
 */
final class BracketPartnerRoundsTest extends TestCase
{
    /**
     * @return array<string, array{int, string}>
     */
    public static function windows(): array
    {
        return [
            'n = 365' => [365, '7316e81054d81388'],
            'n = 503' => [503, '817860b37c7a46c2'],
            'n = 2,400' => [2_400, 'c2e396bf0e359c8a'],
        ];
    }

    /**
     * C2-W-088, C2-W-125 case five: the escapes of text brackets in link content settle without a refusal (C2-W-010,
     * C2-W-133). Hash prefixes are of the carve-js output.
     */
    #[DataProvider('windows')]
    public function testTheEscapesSettle(int $count, string $hash): void
    {
        $input = self::shape($count);

        $result = Writer::formatWithDiagnostics($input);

        self::assertSame([], $result->diagnostics);
        self::assertSame($hash, substr(hash('sha256', $result->source), 0, 16));
        self::assertTrue(TreeEquality::equal(
            (new ReadonlyInput())->tree(Carve::parse($input, null, false)),
            (new ReadonlyInput())->tree(Carve::parse($result->source, null, false)),
        ));
        self::assertSame($result->source, Writer::format($result->source));
    }

    public function testAnEscapedTextBracketInALinkTakesItsPartner(): void
    {
        $source = Writer::format(self::shape(2_400));

        self::assertStringContainsString("\\[a {*[a](u)*}\\[x\\]: /u\n", $source);
    }

    private static function shape(int $count): string
    {
        $parts = ['[a ', '*[a](u)*', "[x]: /u\n"];
        $input = '';
        for ($at = 0; $at < $count; $at++) {
            $input .= $parts[$at % 3];
        }

        return $input;
    }
}

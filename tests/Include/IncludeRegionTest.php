<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeRegion;
use MarkupCarve\Carve\Include\RegionError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-037 to C2-N-043: `Carve::includeRegion()` selects a region as `@region:name` does, with the result carve-js
 * `includeRegion()` returns (carve#7844).
 */
final class IncludeRegionTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: \MarkupCarve\Carve\Include\IncludeRegion}>
     */
    public static function regions(): array
    {
        $ok = static fn (string $text, int $start, int $end): IncludeRegion => new IncludeRegion(true, $text, $start, $end);
        $malformed = new IncludeRegion(false, reason: RegionError::Malformed);
        $missing = new IncludeRegion(false, reason: RegionError::Missing);

        return [
            'the ticket reproduction' => ["a\n%% #region r\nb\n%% #endregion r\nc\n", 'r', false, $ok("b\n", 3, 3)],
            'carve lines between the markers' => [
                "a\n%% #region r\nx\ny\n%% #endregion r\nb\n", 'r', false, $ok("x\ny\n", 3, 4),
            ],
            'an empty region ends before it starts' => ["%% #region r\n%% #endregion\n", 'r', false, $ok('', 2, 1)],
            'nested regions stay selected source' => [
                "%% #region o\n%% #region i\nx\n%% #endregion\n%% #endregion o\n", 'o', false,
                $ok("%% #region i\nx\n%% #endregion\n", 2, 4),
            ],
            'a leading U+FEFF hides no line-1 marker' => ["\u{FEFF}%% #region r\nx\n%% #endregion\n", 'r', false, $ok("x\n", 2, 2)],
            'a Carve region keeps CRLF' => ["%% #region r\r\nx\r\n%% #endregion\r\n", 'r', false, $ok("x\r\n", 2, 2)],
            'a code payload ends each line with LF' => ["%% #region r\r\nx\r\n%% #endregion\r\n", 'r', true, $ok("x\n", 2, 2)],
            'a lone CR stays payload' => ["#region r\n  a\r\n\tb\rc\n#endregion", 'r', true, $ok("  a\n\tb\rc\n", 2, 3)],
            'a last line without a line ending' => ["%% #region r\nx\n%% #endregion", 'r', false, $ok("x\n", 2, 2)],
            'a code marker in code mode' => ["/* #region r */\nx\n/* #endregion */\n", 'r', true, $ok("x\n", 2, 2)],
            'a code marker is text in carve mode' => ["// #region r\nx\n// #endregion\n", 'r', false, $missing],
            'a name the file does not open' => ["%% #region r\nx\n%% #endregion\n", 'q', false, $missing],
            'an empty file' => ['', 'r', false, $missing],
            'an unclosed region' => ["%% #region r\nx\n", 'r', false, $malformed],
            'a mismatched closer' => ["%% #region r\nx\n%% #endregion q\n", 'r', false, $malformed],
            'a repeated name' => ["%% #region r\n%% #endregion\n%% #region r\n%% #endregion\n", 'r', false, $malformed],
            'a malformed marker elsewhere' => ["%% #region-r\n%% #region r\nx\n%% #endregion\n", 'r', false, $malformed],
            'a block comment without its closer' => ["/* #region r\nx\n/* #endregion */\n", 'r', true, $malformed],
            'a lone CR after a marker is content' => ["%% #region r\nx\n%% #endregion\r", 'r', false, $malformed],
        ];
    }

    #[DataProvider('regions')]
    public function testRegion(string $text, string $name, bool $code, IncludeRegion $expected): void
    {
        $this->assertEquals($expected, Carve::includeRegion($text, $name, $code));
    }

    public function testCarveModeIsTheDefault(): void
    {
        $this->assertEquals(
            new IncludeRegion(false, reason: RegionError::Missing),
            Carve::includeRegion("// #region r\nx\n// #endregion\n", 'r'),
        );
    }

    public function testTheReasonIsACodeAndItsMessageTheCarveJsText(): void
    {
        $this->assertSame('missing', Carve::includeRegion('', 'r')->reason?->value);
        $this->assertSame('is not opened in the file', Carve::includeRegion('', 'r')->reason?->message());
        $this->assertSame('malformed', Carve::includeRegion("%% #region r\n", 'r')->reason?->value);
        $this->assertSame(
            'has a malformed or unmatched marker in the file',
            Carve::includeRegion("%% #region r\n", 'r')->reason?->message(),
        );
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7177: with smart typography off, a profile that degrades smart punctuation writes its source, as carve-js and
 * 0.1 do (C2-H-078, C2-H-143 as read in carve#7132, applied to the degraded form of C2-H-165).
 */
final class DegradedSmartOff7177Test extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "\"Q\" it's -- a... b\n";

    /**
     * @param string $source
     * @param bool $smart
     *
     * @return array{string, list<string>}
     */
    private static function rendered(string $source, bool $smart): array
    {
        $result = Carve::renderWithDiagnostics($source, ...Opts::render(['profile' => 'comment', 'smartTypography' => $smart]));

        $diagnostics = [];
        foreach ($result->diagnostics as $diagnostic) {
            $diagnostics[] = $diagnostic->code->value . ' ' . $diagnostic->path;
        }

        return [$result->html, $diagnostics];
    }

    public function testDegradedSmartPunctuationTakesTheSourceWhileSmartTypographyIsOff(): void
    {
        [$html, $diagnostics] = self::rendered(self::SOURCE, false);

        $this->assertSame('<p>"Q" it\'s -- a... b</p>', $html);
        $this->assertSame(
            array_map(static fn (int $at): string => "profile-construct-degraded /children/0/children/{$at}", [0, 2, 4, 6, 8]),
            $diagnostics,
        );
    }

    public function testDegradedSmartPunctuationKeepsTheGlyphsWhileSmartTypographyIsOn(): void
    {
        $this->assertSame('<p>“Q” it’s – a… b</p>', self::rendered(self::SOURCE, true)[0]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function degradedBlocks(): array
    {
        return [
            'a heading' => ["# \"Head\" -- x\n", '<p># "Head" -- x</p>'],
            'a div' => ["::: note\n\"a\" -- b\n:::\n", '<p>"a" -- b</p>'],
        ];
    }

    #[DataProvider('degradedBlocks')]
    public function testDegradedBlockTextTakesTheSourceWhileSmartTypographyIsOff(string $source, string $expected): void
    {
        $this->assertSame($expected, self::rendered($source, false)[0]);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ReversiblePatch;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ReversiblePatch\PatchDirection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-070, C2-T-071: every step of a replay spells a float alike, whatever `serialize_precision` is, so the
 * fingerprints match.
 */
final class FloatPrecisionSettingTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function settings(): array
    {
        return ['shortest' => ['-1'], 'too few digits' => ['5'], 'the old default' => ['14'], 'more digits than needed' => ['17']];
    }

    #[DataProvider('settings')]
    public function testAPatchOfATableWithAWidthReplaysBothDirections(string $precision): void
    {
        $setting = (string)ini_get('serialize_precision');
        ini_set('serialize_precision', $precision);
        try {
            $before = Carve::parse("{widths=2.6}\n| a |\n");
            $after = Carve::parse("{widths=2.6}\n| b |\n");
            $patch = Carve::createReversibleTreePatch($before, $after);
            $forward = Carve::applyReversibleTreePatch($before, $patch, PatchDirection::Forward);
            $inverse = Carve::applyReversibleTreePatch($after, $patch, PatchDirection::Inverse);

            $this->assertSame(Carve::encodeTree($after), Carve::encodeTree($forward));
            $this->assertSame(Carve::encodeTree($before), Carve::encodeTree($inverse));
        } finally {
            ini_set('serialize_precision', $setting);
        }
    }
}

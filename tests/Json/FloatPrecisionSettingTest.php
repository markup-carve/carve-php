<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The JSON of a tree spells a float with the shortest digits that read back, whatever `serialize_precision` is.
 */
final class FloatPrecisionSettingTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "{widths=\"0.3,2.6,33.333333333333\"}\n| a | b | c |\n";

    private string $setting = '-1';

    protected function setUp(): void
    {
        $this->setting = (string)ini_get('serialize_precision');
    }

    protected function tearDown(): void
    {
        ini_set('serialize_precision', $this->setting);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function settings(): array
    {
        return ['more digits than needed' => ['17'], 'too few digits' => ['5']];
    }

    #[DataProvider('settings')]
    public function testATreeIsWrittenAndReadAlike(string $precision): void
    {
        ini_set('serialize_precision', '-1');
        $tree = Carve::parse(self::SOURCE);
        $json = Carve::encodeTree($tree);
        $envelope = Carve::encodeEnvelope($tree);
        $html = Carve::render($tree);
        $this->assertStringContainsString('"width":0.026000000000000002', $json);

        ini_set('serialize_precision', $precision);
        $tree = Carve::parse(self::SOURCE);
        $this->assertSame($json, Carve::encodeTree($tree));
        $this->assertSame($envelope, Carve::encodeEnvelope($tree));
        $this->assertSame($html, Carve::render(Carve::decodeTree($json)));
        $this->assertSame($html, Carve::render(Carve::decodeTree($envelope)));
        $this->assertSame($json, Carve::encodeTree(Carve::migrateTree($json)->tree));
        Carve::validateTree($tree);
        Carve::validateTree($json);
        $this->assertSame($precision, ini_get('serialize_precision'));
    }
}

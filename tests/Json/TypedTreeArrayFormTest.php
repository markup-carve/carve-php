<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The readonly tree built from the encoder's array form equals the one read back from its JSON text.
 */
class TypedTreeArrayFormTest extends TestCase
{
    public function testOpaqueValuesNumbersAndEmptyObjectsMatchTheJsonText(): void
    {
        $json = (string)file_get_contents(dirname(__DIR__) . '/fixtures/typed-tree-array-form.json');
        $expected = self::viaJson(EngineOracleFixture::load('TypedTreeArrayFormTest/trees')['typed-tree-array-form.json']);

        $this->assertSame(serialize($expected), serialize(Carve::decodeTree($json)));
    }

    public function testEveryClauseInputMatchesTheJsonText(): void
    {
        $cases = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/clause-cases.json'), true, 4096);
        $compared = 0;
        foreach ($cases['cases'] as $case) {
            $source = $case['input'] ?? null;
            if (!is_string($source)) {
                continue;
            }
            foreach ([true, false] as $positions) {
                try {
                    $typed = Carve::parse($source, Opts::of($case['options'] ?? []), $positions);
                } catch (CarveOptionError) {
                    // A render or write option the parse call refuses.
                    continue 2;
                }
                $this->assertTrue(self::viaJson(Carve::encodeTree($typed)) == $typed, $case['id']);
                $compared++;
            }
        }
        $this->assertGreaterThan(3000, $compared);
    }

    public function testMalformedUtf8BecomesTheReplacementCharacter(): void
    {
        $source = "bad \xC3 byte\n";
        $expected = self::viaJson(EngineOracleFixture::load('TypedTreeArrayFormTest/trees')['malformed']);

        $this->assertSame(serialize($expected), serialize(Carve::parse($source, null, false)));
    }

    public function testConsumedTreeMatchesTheJsonText(): void
    {
        $source = "# Title {#t}\n\nSome *strong* text[^1] and a [link](/x \"T\").\n\n[^1]: Note.\n\n| a | b |\n|---|---|\n| 1 | 2 |\n";
        $expected = self::viaJson(EngineOracleFixture::load('TypedTreeArrayFormTest/trees')[$source]);

        $this->assertSame(serialize($expected), serialize(Carve::parse($source, null, false)));
    }

    private static function viaJson(string $json): object
    {
        return TypedTree::document(json_decode($json, false, 4096, JSON_THROW_ON_ERROR));
    }
}

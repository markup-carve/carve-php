<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\TestCase;

/**
 * The readonly tree built from the encoder's array form equals the one read back from its JSON text.
 */
class TypedTreeArrayFormTest extends TestCase
{
    public function testOpaqueValuesNumbersAndEmptyObjectsMatchTheJsonText(): void
    {
        $engine = Engine::decodeTree((string)file_get_contents(dirname(__DIR__) . '/fixtures/typed-tree-array-form.json'));

        $this->assertSame(serialize(self::viaJson($engine, null)), serialize(TypedTree::fromInternal($engine, null)));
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
            try {
                $engine = Engine::parse($source, $case['options'] ?? []);
            } catch (CarveOptionError) {
                // A render or write option the parse call refuses.
                continue;
            }
            foreach ([$source, null] as $positions) {
                $this->assertSame(
                    serialize(self::viaJson($engine, $positions)),
                    serialize(TypedTree::fromInternal($engine, $positions)),
                    $case['id'],
                );
                $compared++;
            }
        }
        $this->assertGreaterThan(3000, $compared);
    }

    public function testMalformedUtf8BecomesTheReplacementCharacter(): void
    {
        $engine = Engine::parse("hello world\n");
        $engine->children[0]->children[0]->f['value'] = "bad \xC3 byte";

        $this->assertSame(serialize(self::viaJson($engine, null)), serialize(TypedTree::fromInternal($engine, null)));
    }

    public function testConsumedTreeMatchesTheJsonText(): void
    {
        $source = "# Title {#t}\n\nSome *strong* text[^1] and a [link](/x \"T\").\n\n[^1]: Note.\n\n| a | b |\n|---|---|\n| 1 | 2 |\n";
        $expected = self::viaJson(Engine::parse($source), null);

        $this->assertSame(serialize($expected), serialize(TypedTree::consumeInternal(Engine::parse($source))));
    }

    private static function viaJson(Node $engine, ?string $source): object
    {
        return TypedTree::document(json_decode(TreeEncoder::json($engine, $source), false, 4096, JSON_THROW_ON_ERROR));
    }
}

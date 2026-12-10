<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Value\DocumentData;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeData;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\PatchOperation;
use MarkupCarve\Carve\Test\Support\DependencyArrays;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tree operations read a readonly tree directly; each must give what the engine gives for the source's tree.
 */
final class TypedTreeOperationsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'smart punctuation' => ['"Quoted" -- and...'],
            'abbreviation and symbol' => ["*[HTML]: Hyper\n\nHTML :smile: x\n"],
            'social and code' => ['@user #tag <https://x.y> [link](u) `code` $`m`'],
            'blocks and table' => ["# Head\n\n- a\n- b\n\n| x | y |\n\n> quote\n"],
            'footnote and image' => ["Text[^n] ![alt](i.png)\n\n[^n]: note\n"],
            'attributes' => ["[span]{#id .c k=v} _em_ *strong*\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testTreeOperationsEqualTheEngine(string $source): void
    {
        $typed = Carve::parse($source);
        $engine = EngineOracleFixture::load('TypedTreeOperationsTest/engine')[$this->dataName()];

        $this->assertSame($engine['tree'], Carve::encodeTree($typed));
        $this->assertSame($engine['fingerprint'], Carve::treeFingerprint($typed));
        $this->assertSame($engine['plain'], Carve::plainText($typed));
        $this->assertSame($engine['plain children'], Carve::plainText($typed->children));
        // The envelope is not canonical JSON: its members follow the readonly constructors.
        $this->assertEquals($engine['envelope'], json_decode(Carve::encodeEnvelope($typed), true));
        // A patch holds decoded JSON objects, so it compares by value.
        $this->assertEquals(
            $engine['diff'],
            json_decode((string)json_encode(array_map(
                static fn (PatchOperation $o): array => $o->toArray(),
                Carve::diffTree(Carve::parse("x\n"), $typed),
            )), true),
        );
    }

    public function testIncludeDependenciesReadTheReadonlyTree(): void
    {
        $source = "!include a.crv\n\n> {{ b.crv }}\n\n- x\n\n  {{ c.crv @shift:1 }}\n";

        $this->assertSame(
            EngineOracleFixture::load('TypedTreeOperationsTest/engine')['include dependencies'],
            DependencyArrays::of(Carve::includeDependencies(Carve::parse($source))),
        );
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Ast\Generated\Document}>
     */
    public static function payloads(): array
    {
        $out = ['empty document data' => [new Document([], '3.0', data: new DocumentData([]))]];
        foreach (['{}', '{"a":{}}', '[{}]', '[]', '{"a":[{"b":{}}]}'] as $json) {
            $out['document data ' . $json] = [new Document([], '3.0', data: new DocumentData(['x.y' => new JsonValue($json)]))];
            $out['node data ' . $json] = [
                new Document([new Paragraph([new Text('t', data: new NodeData(['x.y' => new JsonValue($json)]))])], '3.0'),
            ];
        }

        return $out;
    }

    #[DataProvider('payloads')]
    public function testJsonObjectsStayObjects(Document $document): void
    {
        $engine = EngineOracleFixture::load('TypedTreeOperationsTest/engine')[$this->dataName()];

        $this->assertSame($engine['tree'], Carve::encodeTree($document));
        $this->assertSame($engine['envelope'], Carve::encodeEnvelope($document));
        $this->assertSame($engine['refusal'], self::refusal(static fn () => Carve::validateTree($document)));
    }

    private static function refusal(callable $validate): string
    {
        try {
            $validate();
        } catch (CarveTreeError $e) {
            return $e->getMessage();
        }

        return '';
    }

    public function testATreeWithoutPositionsEncodesWithoutThem(): void
    {
        $this->assertSame(
            EngineOracleFixture::load('TypedTreeOperationsTest/engine')['without positions'],
            Carve::encodeTree(Carve::parse("a *b*\n", positions: false)),
        );
    }
}

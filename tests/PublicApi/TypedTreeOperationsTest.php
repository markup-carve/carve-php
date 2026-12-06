<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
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
        $engine = Engine::parse($source, []);

        $this->assertSame(Engine::encodeTree($engine), Carve::encodeTree($typed));
        $this->assertSame(Engine::treeFingerprint($engine), Carve::treeFingerprint($typed));
        $this->assertSame(Engine::plainText($engine), Carve::plainText($typed));
        $this->assertSame(Engine::plainText($engine->children ?? []), Carve::plainText($typed->children));
        // The envelope is not canonical JSON: its members follow the readonly constructors.
        $this->assertEquals(
            json_decode(Engine::encodeEnvelope($engine), true),
            json_decode(Carve::encodeEnvelope($typed), true),
        );
        // A patch holds decoded JSON objects, so it compares by value.
        $this->assertEquals(
            Engine::diffTree(Engine::parse("x\n", []), $engine),
            Carve::diffTree(Carve::parse("x\n"), $typed),
        );
    }

    public function testIncludeDependenciesReadTheReadonlyTree(): void
    {
        $source = "!include a.crv\n\n> {{ b.crv }}\n\n- x\n\n  {{ c.crv @shift:1 }}\n";

        $this->assertSame(
            Engine::includeDependencies(Engine::parse($source, []), []),
            Carve::includeDependencies(Carve::parse($source)),
        );
    }

    public function testATreeWithoutPositionsEncodesWithoutThem(): void
    {
        $this->assertSame(
            Engine::encodeTree(Engine::parse("a *b*\n", [], false)),
            Carve::encodeTree(Carve::parse("a *b*\n", positions: false)),
        );
    }
}

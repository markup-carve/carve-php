<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\ProseMirror\Kit;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6887: `toTree()` and `toTreeWithOrigins()` give a `Document`, the kit's saved tree read back.
 */
final class TypedToTreeTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>|null}>
     */
    public static function documents(): array
    {
        $data = Kit::decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/prosemirror/kit-wire.json'));
        assert(is_array($data));
        $out = [];
        foreach (['loaded' => 'pm', 'edited' => 'pm', 'mapped' => 'doc'] as $group => $key) {
            foreach ($data[$group] ?? [] as $index => $case) {
                $out[$group . ': ' . ($case['name'] ?? $index)] = [$case[$key], $case['mapping'] ?? null];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed>|null $mapping
     */
    #[DataProvider('documents')]
    public function testTheTreeIsTheSavedTreeReadBack(array $doc, ?array $mapping): void
    {
        $mapping = $mapping === null ? null : DeclaredMappings::fromFixture($mapping);
        $saved = (new ProseMirrorToCarve(mapping: $mapping))->savedTree($doc);
        $typed = (new ProseMirrorToCarve(mapping: $mapping))->toTreeWithOrigins($doc);

        self::assertSame(TreeEncoder::canonical(Kit::decode(Kit::encode($saved['tree']))), Carve::encodeTree($typed->tree));
        self::assertSame(Carve::encodeTree($typed->tree), Carve::encodeTree((new ProseMirrorToCarve(mapping: $mapping))->toTree($doc)));
        self::assertSame($saved['origins'], $typed->origins);
        self::assertSame($saved['pointers'], $typed->pointers);
    }
}

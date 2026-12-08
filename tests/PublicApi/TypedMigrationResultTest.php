<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\MigrationArrays;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6887: `Carve::migrateTree()` gives the migrated tree and layout as records, the envelope as JSON text.
 */
final class TypedMigrationResultTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $case) {
            if (($case['kind'] ?? null) !== 'migrate' || !is_string($case['id'] ?? null) || !is_array($case['tree'] ?? null)) {
                continue;
            }
            $source = is_array($case['options'] ?? null) ? ($case['options']['source'] ?? null) : null;
            $json = (string)json_encode($case['tree'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $out[$case['id']] = [$json, is_string($source) ? $source : null];
        }

        return $out;
    }

    #[DataProvider('cases')]
    public function testTheTypedResultHoldsTheMigratedTree(string $json, ?string $source): void
    {
        $arrays = MigrationArrays::of($json, $source);
        $result = Carve::migrateTree($json, $source);

        self::assertSame(TreeEncoder::canonical($arrays->document), Carve::encodeTree($result->tree));
        self::assertInstanceOf(Layout::class, $result->layout);
        self::assertSame($arrays->layout, json_decode((string)json_encode($result->layout), true));
        self::assertEquals($arrays->diagnostics, $result->diagnostics);
        self::assertSame($arrays->envelope, $result->envelope === null ? null : json_decode($result->envelope, true));
    }

    public function testAnEnvelopeKeepsItsVocabularyAndReadsBack(): void
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'id' => 'root', 'children' => []];
        $input = ['astVersion' => '3.0', 'vocabulary' => ['core' => 'https://markup-carve.org/ast/core'], 'document' => $tree];
        $result = Carve::migrateTree((string)json_encode($input));

        self::assertNotNull($result->envelope);
        self::assertSame('root', Carve::decodeTree($result->envelope)->id);
        self::assertSame($input['vocabulary'], json_decode($result->envelope, true)['vocabulary'] ?? null);
        self::assertSame('root', $result->tree->id);
    }

    public function testAnEnvelopeDeclarationAdmitsTheDocumentData(): void
    {
        $document = [
            'type' => 'document',
            'astVersion' => '3.0',
            'data' => ['org.example.x' => ['n' => 1]],
            'children' => [],
        ];
        $declaration = ['name' => 'org.example.x', 'version' => '1', 'required' => false, 'slots' => []];
        $input = ['astVersion' => '3.0', 'extensions' => [$declaration], 'document' => $document];

        $result = Carve::migrateTree((string)json_encode($input));

        self::assertSame(['org.example.x' => ['n' => 1]], json_decode(Carve::encodeTree($result->tree), true)['data'] ?? null);
    }
}

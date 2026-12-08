<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 stage I1: the importer's tree is built from its arrays and equals the tree its JSON text reads into.
 */
final class TypedTreeConsumeArrayTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function trees(): array
    {
        $doc = static fn (array $children, array $more = []): array => [
            'type' => 'document',
            'astVersion' => AstVersion::CURRENT,
            'children' => $children,
        ] + $more;
        $text = ['type' => 'text', 'value' => ' '];

        return [
            'shared text arrays' => [
                $doc([['type' => 'paragraph', 'children' => [$text, ['type' => 'emphasis', 'children' => [$text]], $text]]]),
            ],
            'a NUL outside attributes' => [$doc([['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => "a\0b"]]]])],
            'invalid UTF-8' => [$doc([['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => "a\xC3b"]]]])],
            'attributes on a block and an inline' => [
                $doc([
                    [
                        'type' => 'block_quote',
                        'attrs' => ['id' => "x\0", 'classes' => ['c'], 'keyValues' => [['k', 'v']]],
                        'children' => [
                            [
                                'type' => 'paragraph',
                                'children' => [
                                    [
                                        'type' => 'span',
                                        'attrs' => ['classes' => ['s']],
                                        'children' => [['type' => 'text', 'value' => 'a']],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]),
            ],
            'kinds as cases' => [
                $doc([['type' => NodeType::Paragraph, 'children' => [['type' => NodeType::Text, 'value' => 'k']]]], ['lang' => 'de']),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $tree
     */
    #[DataProvider('trees')]
    public function testTheBuiltTreeEqualsTheTreeItsJsonReads(array $tree): void
    {
        $json = (string)json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $expected = TypedTree::json(TreeReader::document($json));

        $this->assertSame($expected, TypedTree::json(TypedTree::consumeArray($tree)));
        $this->assertSame([], $tree);
    }

    public function testAFieldTheNodeDoesNotHoldIsRefusedWithItsPointer(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => AstVersion::CURRENT,
            'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x', 'bogus' => 1]]]],
        ];

        $this->expectException(CarveTreeError::class);
        $this->expectExceptionMessage('unknown-field at /children/0/children/0/bogus');
        TypedTree::consumeArray($tree);
    }

    public function testAFieldAnAttributeRecordDoesNotHoldIsRefusedWithItsPointer(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => AstVersion::CURRENT,
            'children' => [['type' => 'paragraph', 'attrs' => ['id' => 'x', 'bogus' => 'y'], 'children' => []]],
        ];

        $this->expectException(CarveTreeError::class);
        $this->expectExceptionMessage('unknown-field at /children/0/attrs/bogus');
        TypedTree::consumeArray($tree);
    }

    public function testAValueOutsideItsSetIsRefusedAsTheSchemaRefusesIt(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => AstVersion::CURRENT,
            'children' => [['type' => 'paragraph', 'role' => 'nonsense', 'children' => []]],
        ];

        $this->expectException(CarveTreeError::class);
        $this->expectExceptionMessage('invalid-value at /children/0/role');
        TypedTree::consumeArray($tree);
    }

    public function testAnImportWhoseHubAddsAFieldTheNodeDoesNotHoldIsRefused(): void
    {
        $finish = static function (array $children): array {
            $children[0]['bogus'] = 'x';

            return $children;
        };

        $this->expectException(CarveTreeError::class);
        $this->expectExceptionMessage('schema at /children/0/bogus');
        HtmlImporter::import('<p>x</p>', finish: $finish);
    }

    public function testAnImportWhoseHubChangedTheTreeKeepsEveryCheckOfTheReader(): void
    {
        $finish = static function (array $children): array {
            $children[0]['attrs'] = ['keyValues' => [['x', '1'], ['X', '2']]];

            return $children;
        };

        $this->expectException(CarveTreeError::class);
        $this->expectExceptionMessage('duplicate-attribute-key at /children/0/attrs/keyValues/1/0');
        HtmlImporter::import('<p>x</p>', finish: $finish);
    }
}

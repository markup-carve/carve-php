<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Test\Support\CopyResults;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Writer\FlatSlots;
use MarkupCarve\Carve\Writer\LineEndBlanks;
use MarkupCarve\Carve\Writer\NodeRead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The writer's tree edits copy a readonly tree as they copied the former array form (#6658): the flattened slots, the
 * trimmed line ends and an edit of every node, for every tree the clause cases write.
 */
final class ReadonlyPathCopiesTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function trees(): array
    {
        $cases = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/conformance/clause-cases.json'), true, 4096);
        $trees = [];
        foreach (is_array($cases) && is_array($cases['cases'] ?? null) ? $cases['cases'] : [] as $case) {
            $json = is_array($case) && is_array($case['tree'] ?? null) ? (string)json_encode($case['tree']) : null;
            if ($json !== null && is_string($case['id'] ?? null) && self::decoded($json) !== null) {
                $trees[$case['id']] = [$json];
            }
        }
        $trees['blocks in a cell and a caption'] = [(string)json_encode(self::slotsTree())];

        return $trees;
    }

    #[DataProvider('trees')]
    public function testFlatSlotsCopyAsTheArrayFormDid(string $json): void
    {
        $this->assertSame($this->recorded(0), CopyResults::hash(CopyResults::flatSlots(Carve::decodeTree($json))));
    }

    #[DataProvider('trees')]
    public function testLineEndBlanksCopyAsTheArrayFormDid(string $json): void
    {
        $document = Carve::decodeTree($json);
        $removed = [];

        $this->assertInstanceOf(Document::class, LineEndBlanks::trimmed($document, [], $removed));
        $this->assertSame($this->recorded(1), CopyResults::hash(CopyResults::lineEnds($document)));
    }

    #[DataProvider('trees')]
    public function testEachNodeEditCopiesAsTheArrayFormDid(string $json): void
    {
        $this->assertSame($this->recorded(2), CopyResults::hash(CopyResults::eachNode(Carve::decodeTree($json))));
    }

    /**
     * A caption whose first text is blank keeps the text merged after it.
     */
    public function testCaptionOfMergedTextIsKept(): void
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $tree = self::slotsTree();
        $tree['children'][0]['caption']['children'] = [
            ['type' => 'paragraph', 'children' => [$text('  '), $text('x')]],
            ['type' => 'paragraph', 'children' => []],
        ];

        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));

        $this->assertStringContainsString("^ x\n", $written->source);
    }

    /**
     * A block of a kind no readonly node holds is refused before the writer flattens anything (#6658, ruling option 2).
     */
    public function testAnUnknownKindIsRefused(): void
    {
        $paragraph = ['type' => NodeType::Paragraph, 'children' => [['type' => NodeType::Text, 'value' => 'x']]];
        $tree = [
            'type' => NodeType::Document,
            'children' => [
                [
                    'type' => NodeType::Paragraph,
                    'children' => [['type' => NodeType::Text, 'value' => 'a']],
                    'caption' => ['type' => NodeType::Caption, 'children' => [$paragraph, ['type' => 'mystery']]],
                ],
            ],
        ];

        $this->expectException(CarveTreeError::class);
        ReadonlyTree::document($tree);
    }

    public function testTheBuiltTreeIsFlattenedAndTrimmed(): void
    {
        $document = Carve::decodeTree((string)json_encode(self::slotsTree()));
        $read = new NodeRead();
        $flat = FlatSlots::of($read, $document);
        $removed = [];
        $trimmed = LineEndBlanks::trimmed($document, [], $removed);

        $this->assertNotNull($flat);
        $this->assertNotSame($document, $trimmed);
        $this->assertNotSame([], $removed);
    }

    /**
     * A caption of two paragraphs, a cell of a quote, and texts that end lines with spaces.
     *
     * @return array<string, mixed>
     */
    private static function slotsTree(): array
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $paragraph = static fn (array ...$children): array => ['type' => 'paragraph', 'children' => $children];

        return [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'table',
                    'columns' => [['type' => 'table_column']],
                    'caption' => ['type' => 'caption', 'children' => [$paragraph($text('one ')), $paragraph($text('two'))]],
                    'children' => [
                        [
                            'type' => 'table_body',
                            'children' => [
                                [
                                    'type' => 'table_row',
                                    'children' => [
                                        [
                                            'type' => 'table_cell',
                                            'header' => false,
                                            'children' => [['type' => 'block_quote', 'children' => [$paragraph($text('a'))]]],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                $paragraph($text('end  '), ['type' => 'soft_break'], $text('  '), ['type' => 'soft_break'], $text('x')),
            ],
        ];
    }

    private static function decoded(string $json): ?Document
    {
        try {
            return Carve::decodeTree($json);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The hash `tests/fixtures/writer/tree-copies.json` holds at `$at` for the tree of this case.
     */
    private function recorded(int $at): ?string
    {
        $recorded = json_decode((string)file_get_contents(dirname(__DIR__) . '/fixtures/writer/tree-copies.json'), true);
        $hashes = is_array($recorded) ? $recorded[$this->dataName()] ?? null : null;

        return is_array($hashes) && is_string($hashes[$at] ?? null) ? $hashes[$at] : null;
    }
}

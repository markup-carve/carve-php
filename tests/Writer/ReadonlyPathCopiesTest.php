<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Writer\FlatSlots;
use MarkupCarve\Carve\Writer\LineEndBlanks;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The writer's tree edits copy a readonly tree as they copy the array form (#6658, stage W4): the flattened slots, the
 * trimmed line ends and an edit of every node, for every tree the clause cases write.
 */
final class ReadonlyPathCopiesTest extends TestCase
{
    /**
     * The fields that hold value objects on a readonly node.
     *
     * @var array<string>
     */
    private const VALUE_FIELDS = ['attrs', 'metadata', 'data', 'pos', 'segments'];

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
    public function testFlatSlotsCopyBothForms(string $json): void
    {
        $document = Carve::decodeTree($json);
        $read = new NodeRead();
        $array = FlatSlots::of($read, self::arrays($document));
        $readonly = FlatSlots::of($read, $document);

        $this->assertSame($array === null, $readonly === null);
        if ($array === null || $readonly === null) {
            return;
        }
        $this->assertSame(self::array($array->children), self::array($readonly->children));
        $lost = [new Diagnostic('write-loss', Severity::Warning, Channel::RenderLoss, 'lost', '/children/0/children/0')];
        $this->assertEquals($array->losses([]), $readonly->losses([]));
        $this->assertEquals($array->losses($lost), $readonly->losses($lost));
    }

    #[DataProvider('trees')]
    public function testLineEndBlanksCopyBothForms(string $json): void
    {
        $document = Carve::decodeTree($json);
        $arrayRemoved = [];
        $readonlyRemoved = [];
        $array = LineEndBlanks::trimmed(self::arrays($document), [], $arrayRemoved);
        $readonly = LineEndBlanks::trimmed($document, [], $readonlyRemoved);

        $this->assertInstanceOf(Document::class, $readonly);
        $this->assertSame($array, self::arrays($readonly));
        $this->assertSame($arrayRemoved, $readonlyRemoved);
    }

    #[DataProvider('trees')]
    public function testEachNodeEditCopiesBothForms(string $json): void
    {
        $document = Carve::decodeTree($json);
        $read = new NodeRead();
        $edit = function (Node|array $node) use ($read, &$edit): Node|array|null {
            $node = $read->is($node, NodeType::Text) ? $read->withValue($node, $read->value($node) . '!') : $node;
            $pairs = $read->keyValues($node);
            if ($pairs !== []) {
                $node = $read->withKeyValues($node, array_map(static fn (array $pair): array => [$pair[0], $pair[1] . '!'], $pairs));
            }

            return $read->withEachNode($node, $edit, self::VALUE_FIELDS) ?? $node;
        };
        $array = $read->withEachNode(self::arrays($document), $edit, self::VALUE_FIELDS);
        $readonly = $read->withEachNode($document, $edit, self::VALUE_FIELDS);

        $this->assertSame($array === null, $readonly === null);
        if ($array !== null && $readonly !== null) {
            $this->assertInstanceOf(Document::class, $readonly);
            $this->assertSame($array, self::arrays($readonly));
        }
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
     * The loss of a block of a kind the writer does not know names that kind.
     */
    public function testLossOfAnUnknownKindNamesIt(): void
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

        $flat = FlatSlots::of(new NodeRead(), $tree);

        $this->assertNotNull($flat);
        $messages = array_map(static fn (Diagnostic $loss): string => $loss->message, $flat->losses([]));
        $this->assertStringContainsString('mystery', implode("\n", $messages));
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
     * @return array<string, mixed>
     */
    private static function arrays(Document $document): array
    {
        return (new ReadonlyInput(kinds: true))->tree($document);
    }

    /**
     * The array form of `$node`, the readonly nodes the writer makes inside an array tree included.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function array(Node|array $node): array
    {
        if ($node instanceof Node) {
            return (new ReadonlyInput(kinds: true))->subtree($node);
        }

        return array_map(
            static fn (mixed $value): mixed => $value instanceof Node || is_array($value) ? self::array($value) : $value,
            $node,
        );
    }
}

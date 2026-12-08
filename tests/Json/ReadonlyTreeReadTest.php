<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarvePatchError;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Layout\CarveLayoutError;
use MarkupCarve\Carve\Layout\LayoutReader;
use MarkupCarve\Carve\Layout\TreeSlots;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The JSON entry points read into readonly nodes with no engine tree in between, and keep what the engine read did.
 */
final class ReadonlyTreeReadTest extends TestCase
{
    /**
     * @var string
     */
    private const EXTENSION_TREE = '{"type":"document","astVersion":"3.0","children":[{"type":"block_extension",'
        . '"name":"org.example.chart","version":"1","children":[],'
        . '"slots":{"b":[{"type":"paragraph","children":[{"type":"text","value":"B"}]}],'
        . '"a":[{"type":"paragraph","children":[{"type":"text","value":"A"}]}]},'
        . '"fallback":[{"type":"paragraph","children":[{"type":"text","value":"F"}]}]}],'
        . '"extensions":[{"name":"org.example.chart","version":"1","required":false,"slots":["b","a"]}]}';

    public function testNulInATextValueReadsAsReplacementCharacter(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":'
            . '[{"type":"text","value":"a\u0000b"}]}]}';

        $this->assertStringContainsString('"value":"a' . "\u{FFFD}" . 'b"', Carve::encodeTree(Carve::decodeTree($json)));
    }

    public function testNulInAnAttributeIsKept(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","attrs":{"id":"i\u0000d"},'
            . '"children":[{"type":"text","value":"ab"}]}]}';

        $this->assertStringContainsString('"id":"i\u0000d"', Carve::encodeTree(Carve::decodeTree($json)));
    }

    public function testNulInAPositionFileIsKept(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[{"type":"text",'
            . '"value":"ab","pos":{"startLine":1,"endLine":1,"startColumn":1,"endColumn":3,"startOffset":0,'
            . '"endOffset":2,"file":"a\u0000.crv"}}]}]}';

        $this->assertStringContainsString('"file":"a\u0000.crv"', Carve::encodeTree(Carve::decodeTree($json)));
    }

    public function testExpansionsPastTheDerivedTextBudgetAreDropped(): void
    {
        $paragraph = static fn (int $bytes): array => [

            'type' => 'paragraph',
            'children' => [
                ['type' => 'abbreviation', 'key' => 'A', 'namespace' => 'abbr', 'expansion' => str_repeat('e', $bytes)],
            ],
        ];
        $json = (string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'srcByteLength' => 1,
            'children' => [$paragraph(600000), $paragraph(600000), $paragraph(10)],
        ]);

        $lengths = [];
        foreach (Carve::decodeTree($json)->children as $block) {
            $this->assertInstanceOf(Paragraph::class, $block);
            $abbreviation = $block->children[0];
            $this->assertInstanceOf(Abbreviation::class, $abbreviation);
            $lengths[] = $abbreviation->expansion === null ? null : strlen($abbreviation->expansion);
        }

        $this->assertSame([600000, null, 10], $lengths);
    }

    public function testAPatchWhoseResultIsNoTreeIsRefusedAsAPatchError(): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[]}');

        $this->expectException(CarvePatchError::class);
        $this->expectExceptionMessage('the result is no tree');
        Carve::applyPatch($tree, Opts::operations([['op' => 'add', 'path' => '/children/-', 'value' => ['type' => 'nonsense']]]));
    }

    public function testAPatchedTextValueReadsLikeADecodedOne(): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":'
            . '[{"type":"text","value":"ab"}]}]}');

        $patched = Carve::applyPatch(
            $tree,
            Opts::operations([['op' => 'replace', 'path' => '/children/0/children/0/value', 'value' => "c\0"]]),
        );

        $this->assertStringContainsString('"value":"c' . "\u{FFFD}" . '"', Carve::encodeTree($patched));
    }

    public function testValidateTreeOfJsonRefusesWhatDecodeTreeRefuses(): void
    {
        $this->expectException(CarveTreeError::class);
        Carve::validateTree('{"type":"document","astVersion":"4.0","children":[]}');
    }

    public function testLayoutReaderOrdersSlotsByTheReadonlyTreesDeclaration(): void
    {
        $tree = Carve::decodeTree(self::EXTENSION_TREE);
        $record = [
            'version' => 2,
            'encoding' => 'utf-8',
            'source' => 'abc',
            'lineEndings' => 'none',
            'bom' => false,
            'nodes' => [
                ['path' => '/children/0/slots/b/0', 'startByte' => 0, 'endByte' => 1],
                ['path' => '/children/0/slots/a/0', 'startByte' => 0, 'endByte' => 1],
            ],
        ];

        $reader = new LayoutReader(new TreeSlots($tree));
        $this->assertCount(2, $reader->json((string)json_encode($record))->nodes);

        $record['nodes'] = array_reverse($record['nodes']);
        $this->expectException(CarveLayoutError::class);
        $reader->json((string)json_encode($record));
    }
}

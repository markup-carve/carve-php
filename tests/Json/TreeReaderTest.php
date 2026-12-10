<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\HeldRefusedTrees;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TreeReaderTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function accepted(): array
    {
        $out = [];
        foreach (glob(dirname(__DIR__, 2) . '/spec/trees/{nodes,examples-*}.json', GLOB_BRACE) ?: [] as $file) {
            $data = json_decode((string)file_get_contents($file), true);
            foreach ($data['trees'] as $entry) {
                $out[basename($file) . ':' . $entry['id']] = [json_encode($entry['tree'], JSON_THROW_ON_ERROR)];
            }
        }

        return $out;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function refused(): array
    {
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/trees/refused.json'), true);
        $out = [];
        foreach ($data['trees'] as $entry) {
            if (!isset(HeldRefusedTrees::IDS[$entry['id']])) {
                $out[$entry['id']] = [json_encode($entry['tree'], JSON_THROW_ON_ERROR)];
            }
        }

        return $out;
    }

    public function testHeldRefusedTreesAreStillAccepted(): void
    {
        $this->assertSame([], array_diff_key(HeldRefusedTrees::IDS, Corpus::refusedTrees()), 'A held id names no refused tree');
        $data = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/trees/refused.json'), true);
        foreach ($data['trees'] as $entry) {
            if (isset(HeldRefusedTrees::IDS[$entry['id']])) {
                HeldRefusedTrees::assertStillAccepted($entry['id'], $entry['tree']);
            }
        }
    }

    #[DataProvider('accepted')]
    public function testAcceptedTrees(string $json): void
    {
        self::assertInstanceOf(Node::class, TreeReader::read($json));
    }

    #[DataProvider('refused')]
    public function testRefusedTrees(string $json): void
    {
        $this->expectException(CarveTreeError::class);
        TreeReader::read($json);
    }

    public function testC2A013EnvelopeVersionIsRefused(): void
    {
        $this->assertReason(
            TreeErrorReason::InvalidEnvelope,
            'envelope-version',
            '{"astVersion":"3.1","document":{"type":"document","astVersion":"3.0","children":[]}}',
        );
    }

    public function testC2A017DuplicateDeclarationIsRefused(): void
    {
        $declaration = '{"name":"org.example.x","version":"1","required":false,"slots":[]}';
        $this->assertReason(
            TreeErrorReason::InvalidExtension,
            'duplicate-extension-declaration',
            '{"type":"document","astVersion":"3.0","children":[],"extensions":[' . $declaration . ',' . $declaration . ']}',
        );
    }

    public function testC2A018RequiredExtensionIsRefused(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[],"extensions":[{"name":"'
            . 'org.example.x","version":"1","required":true,"slots":[]}]}';
        $this->assertReason(TreeErrorReason::UnknownRequiredExtension, 'required-extension', $json);
        self::assertInstanceOf(Node::class, TreeReader::read($json, ['extensions' => ['org.example.x' => '1']]));
    }

    public function testC2A029UndeclaredDataIsRefused(): void
    {
        $this->assertReason(
            TreeErrorReason::ReaderCheck,
            'data-undeclared',
            '{"type":"document","astVersion":"3.0","children":[],"data":{"org.example.x":1}}',
        );
    }

    public function testC2A035DuplicateAttributeKeyIsRefused(): void
    {
        $this->assertReason(
            TreeErrorReason::ReaderCheck,
            'duplicate-attribute-key',
            '{"type":"document","astVersion":"3.0","children":[],"attrs":{"keyValues":[['
                . '"X","1"],["x","2"]]}}',
        );
    }

    public function testC2A171DepthIsRefused(): void
    {
        $child = '{"type":"paragraph","children":[]}';
        for ($i = 0; $i < 201; $i++) {
            $child = '{"type":"block_quote","children":[' . $child . ']}';
        }
        $this->assertReason(TreeErrorReason::TooDeep, 'depth', '{"type":"document","astVersion":"3.0","children":[' . $child . ']}');
    }

    public function testC2A171ParserTreesAtBothLimitsAreAccepted(): void
    {
        $source = str_repeat('> ', 200) . 'x' . "\n\n" . str_repeat('- ', 100) . 'y' . "\n\n" . str_repeat('{_', 200) . 'z'
            . str_repeat('_}', 200);
        self::assertInstanceOf(Node::class, TreeReader::read(Carve::encodeTree(Carve::parse($source))));
    }

    public function testC2A171InlineDepthIsRefused(): void
    {
        $child = '{"type":"text","value":"x"}';
        for ($i = 0; $i < 201; $i++) {
            $child = '{"type":"' . ($i % 2 === 0 ? 'emphasis' : 'link') . '","children":[' . $child . ']' . ($i % 2 === 0
                ? '' : ',"href":"u"') . '}';
        }
        $this->assertReason(
            TreeErrorReason::TooDeep,
            'depth',
            '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":['
                . $child . ']}]}',
        );
    }

    public function testC2A171ListAndInlineNoteLevelsAreCounted(): void
    {
        $block = '{"type":"paragraph","children":[]}';
        for ($i = 0; $i < 101; $i++) {
            $block = '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":['
                . '{"type":"list_item","children":[' . $block . ']}]}';
        }
        $this->assertReason(TreeErrorReason::TooDeep, 'depth', '{"type":"document","astVersion":"3.0","children":[' . $block . ']}');

        $block = '{"type":"paragraph","children":[]}';
        for ($i = 0; $i < 101; $i++) {
            $block = '{"type":"definition_list","children":['
                . '{"type":"definition_term","children":[{"type":"text","value":"x"}]},'
                . '{"type":"definition_description","children":[' . $block . ']}]}';
        }
        $this->assertReason(TreeErrorReason::TooDeep, 'depth', '{"type":"document","astVersion":"3.0","children":[' . $block . ']}');

        $inline = '{"type":"text","value":"x"}';
        for ($i = 0; $i < 201; $i++) {
            $inline = '{"type":"inline_footnote","children":[' . $inline . ']}';
        }
        $this->assertReason(TreeErrorReason::TooDeep, 'depth', '{"type":"document","astVersion":"3.0","children":['
            . '{"type":"paragraph","children":[' . $inline . ']}]}');
    }

    public function testC2A171IncludeChildrenStartAgainAtLevelZero(): void
    {
        $quotes = static function (int $n, string $inner): string {
            for ($i = 0; $i < $n; $i++) {
                $inner = '{"type":"block_quote","children":[' . $inner . ']}';
            }

            return $inner;
        };
        $include = '{"type":"include","path":"a.crv","file":"a.crv","children":[' . $quotes(
            150,
            '{"type":"paragraph","children":[]}',
        ) . ']}';
        self::assertInstanceOf(Node::class, TreeReader::read('{"type":"document","astVersion":"3.0","children":['
            . $quotes(150, $include) . ']}'));
    }

    public function testC2A181ReversedRangeIsRefused(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[{"type":"include","path":"a","options":{"rows":"9-2"}}]}';
        $this->assertReason(TreeErrorReason::ReaderCheck, 'include-range', $json);
    }

    public function testC2A189NodeInDataIsRefused(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[],'
            . '"extensions":[{"name":"org.example.x","version":"1","required":false,"slots":[]}],'
            . '"data":{"org.example.x":[{"type":"text","value":"x"}]}}';
        $this->assertReason(TreeErrorReason::ReaderCheck, 'data-holds-node', $json);
    }

    public function testC2A189AnObjectWhoseTypeNamesNoCoreNodeIsOpaqueData(): void
    {
        foreach (['data', 'props'] as $field) {
            $value = '{"type":"metadata","pos":1,"children":[{"type":"note"}]}';
            $json = $field === 'data'
                ? '{"type":"document","astVersion":"3.0","children":[],'
                    . '"extensions":[{"name":"org.example.x","version":"1","required":false,"slots":[]}],'
                    . '"data":{"org.example.x":' . $value . '}}'
                : '{"type":"document","astVersion":"3.0",'
                    . '"extensions":[{"name":"org.example.x","version":"1","required":false,"slots":[]}],'
                    . '"children":[{"type":"block_extension","name":"org.example.x","version":"1","props":'
                    . $value . ',"children":[],"fallback":[]}]}';
            self::assertInstanceOf(Node::class, TreeReader::read($json));
        }
    }

    #[DataProvider('refused')]
    public function testCheckRefusesWhatReadRefuses(string $json): void
    {
        try {
            TreeReader::read($json);
            self::fail('Expected CarveTreeError');
        } catch (CarveTreeError $expected) {
        }
        try {
            TreeReader::check($json);
            self::fail('Expected CarveTreeError');
        } catch (CarveTreeError $error) {
            self::assertSame(
                [$expected->reason, $expected->path, $expected->getMessage()],
                [$error->reason, $error->path, $error->getMessage()],
            );
        }
    }

    #[DataProvider('accepted')]
    public function testCheckAcceptsWhatReadAccepts(string $json): void
    {
        TreeReader::check($json);
        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: \MarkupCarve\Carve\Json\TreeErrorReason}>
     */
    public static function nestedSchemaErrors(): array
    {
        $paragraph = static fn (string $children): string => '{"type":"document","astVersion":"3.0","children":'
            . '[{"type":"paragraph","children":' . $children . '}]}';

        return [
            'unknown property' => [
                $paragraph('[{"type":"text","value":"a","bogus":1}]'),
                '/children/0/children/0/bogus',
                TreeErrorReason::UnknownField,
            ],
            'unknown type' => [$paragraph('[{"type":"nope","value":"a"}]'), '/children/0/children/0', TreeErrorReason::UnknownNodeType],
            'no type' => [$paragraph('[{"value":"a"}]'), '/children/0/children/0', TreeErrorReason::InvalidValue],
            'type not a string' => [$paragraph('[{"type":5}]'), '/children/0/children/0', TreeErrorReason::InvalidValue],
            'not an object' => [$paragraph('["a"]'), '/children/0/children/0', TreeErrorReason::InvalidValue],
            'block in inline' => [
                $paragraph('[{"type":"paragraph","children":[]}]'),
                '/children/0/children/0',
                TreeErrorReason::MisplacedNode,
            ],
            'second child' => [
                $paragraph('[{"type":"text","value":"a"},{"type":"text","value":3}]'),
                '/children/0/children/1/value',
                TreeErrorReason::InvalidValue,
            ],
        ];
    }

    /**
     * The schema pointer names the field of the node whose type selects its branch, as before the type dispatch.
     */
    #[DataProvider('nestedSchemaErrors')]
    public function testNestedSchemaErrorPointer(string $json, string $pointer, TreeErrorReason $reason): void
    {
        foreach (['read', 'check'] as $method) {
            try {
                TreeReader::$method($json);
                self::fail('Expected CarveTreeError');
            } catch (CarveTreeError $error) {
                self::assertSame([$reason, $pointer], [$error->reason, $error->path]);
                self::assertStringStartsWith('$', $error->getMessage(), 'a schema refusal');
            }
        }
    }

    /**
     * An invalid node under a deep run of inline containers is refused at its own pointer; checking each level's
     * branch once keeps this linear (it took about twice as long per level before).
     */
    public function testInvalidNodeUnderDeepInlineNestingIsRefusedAtItsPointer(): void
    {
        $node = ['type' => 'nope'];
        for ($i = 0; $i < 40; $i++) {
            $node = ['type' => 'superscript', 'children' => [$node]];
        }
        $json = json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => [$node]]]]);
        try {
            TreeReader::read((string)$json);
            self::fail('Expected CarveTreeError');
        } catch (CarveTreeError $error) {
            $path = '/children/0' . str_repeat('/children/0', 41);
            self::assertSame([TreeErrorReason::UnknownNodeType, $path], [$error->reason, $error->path]);
            self::assertStringStartsWith('$', $error->getMessage(), 'a schema refusal');
        }
    }

    /**
     * An integral float reads as the integer its JSON encoding gives, so `1.0` offsets still place the node.
     */
    public function testIntegralFloatPositionsReadAsIntegers(): void
    {
        $json = '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[{"type":"text",'
            . '"value":"a","pos":{"startLine":1,"endLine":1.0,"startColumn":1,"endColumn":2,"startOffset":0.0,"endOffset":1.0}}]}]}';
        $text = TreeReader::read($json)->children[0]->children[0] ?? null;

        self::assertNotNull($text);
        self::assertSame([0, 1], [$text->start, $text->end]);
        self::assertSame(
            ['startLine' => 1, 'endLine' => 1, 'startColumn' => 1, 'endColumn' => 2, 'startOffset' => 0, 'endOffset' => 1],
            $text->layout['pos'],
        );
    }

    private function assertReason(TreeErrorReason $reason, string $detail, string $json): void
    {
        try {
            TreeReader::read($json);
            self::fail('Expected CarveTreeError');
        } catch (CarveTreeError $error) {
            self::assertSame($reason, $error->reason);
            self::assertStringStartsWith($detail . ' at ', $error->getMessage());
            self::assertStringStartsWith('/', $error->path);
        }
    }
}

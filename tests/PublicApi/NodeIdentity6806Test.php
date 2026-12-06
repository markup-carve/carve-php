<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Test\Support\Opts;
use InvalidArgumentException;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Json\TreeError;
use PHPUnit\Framework\TestCase;

final class NodeIdentity6806Test extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source = "First.\n\nSecond."): array
    {
        $tree = json_decode(Carve::toJson($source), true, 512, JSON_THROW_ON_ERROR);
        $tree['extensions'] = [['name' => 'carve.identity', 'version' => '1', 'required' => false, 'slots' => []]];

        return $tree;
    }

    public function testDuplicateAndEmptyHostIdsAreRejected(): void
    {
        $tree = self::tree();
        $tree['children'][0]['data']['carve.identity'] = ['id' => 'same'];
        $tree['children'][1]['data']['carve.identity'] = ['id' => 'same'];
        try {
            Carve::validateTree(Opts::treeInput($tree));
            self::fail('Duplicate identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/children/1/data/carve.identity/id', $error->pointer);
        }
        $tree['children'][1]['data']['carve.identity']['id'] = '';
        try {
            Carve::validateTree(Opts::treeInput($tree));
            self::fail('Empty identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/children/1/data/carve.identity/id', $error->pointer);
        }
    }

    public function testNullAndMetadataDuplicateHostIdsAreRejected(): void
    {
        $tree = self::tree();
        $tree['children'][0]['data']['carve.identity'] = null;
        try {
            Carve::validateTree(Opts::treeInput($tree));
            self::fail('Null identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/children/0/data/carve.identity/id', $error->pointer);
        }
        $tree['children'][0]['data']['carve.identity'] = ['id' => 'same'];
        $tree['metadata']['title'] = [['type' => 'text', 'value' => 'Title', 'data' => ['carve.identity' => ['id' => 'same']]]];
        try {
            Carve::validateTree(Opts::treeInput($tree));
            self::fail('Metadata duplicate identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/metadata/title/0/data/carve.identity/id', $error->pointer);
        }
    }

    public function testNestedMetadataFieldDuplicateHostIdIsRejected(): void
    {
        $tree = self::tree();
        $tree['children'][0]['data']['carve.identity'] = ['id' => 'same'];
        $tree['metadata']['fields']['topics'] = [
            'kind' => 'list',
            'value' => [
                [
                    'kind' => 'map',
                    'value' => [

                        'detail' => [
                            'kind' => 'inlines',
                            'value' => [['type' => 'text', 'value' => 'Detail', 'data' => ['carve.identity' => ['id' => 'same']]]],
                        ],
                    ],
                ],
            ],
        ];
        try {
            Carve::validateTree(Opts::treeInput($tree));
            self::fail('Nested metadata duplicate identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/metadata/fields/topics/value/0/value/detail/value/0/data/carve.identity/id', $error->pointer);
        }
    }

    public function testMetadataMapDuplicateUsesCanonicalKeyOrder(): void
    {
        $tree = self::tree('First.');
        $tree['metadata']['fields'] = [
            'z' => ['kind' => 'inlines', 'value' => [['type' => 'text', 'value' => 'Z', 'data' => ['carve.identity' => ['id' => 'same']]]]],
            'a' => ['kind' => 'inlines', 'value' => [['type' => 'text', 'value' => 'A', 'data' => ['carve.identity' => ['id' => 'same']]]]],
        ];
        try {
            Carve::validateTree(Opts::treeInput($tree));
            self::fail('Duplicate identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/metadata/fields/z/value/0/data/carve.identity/id', $error->pointer);
        }
    }

    public function testVersionOneHasNoSlotsAndUnknownOptionalVersionIsOpaque(): void
    {
        $tree = self::tree();
        $tree['extensions'][0]['slots'] = ['extra'];
        try {
            Carve::validateTree(Opts::treeInput($tree));
            self::fail('Identity slots were accepted.');
        } catch (TreeError $error) {
            self::assertSame('/extensions', $error->pointer);
        }
        $tree['extensions'][0]['slots'] = [];
        $tree['extensions'][0]['required'] = true;
        try {
            Carve::validateTree(Opts::treeInput($tree));
            self::fail('Required identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/extensions', $error->pointer);
        }
        $tree['extensions'][0]['slots'] = [];
        $tree['extensions'][0]['required'] = false;
        $tree['extensions'][0]['version'] = '2';
        $tree['children'][0]['data']['carve.identity'] = ['opaque' => 12];
        Carve::validateTree(Opts::treeInput($tree));
    }

    public function testPriorHostIdSurvivesSiblingInsertion(): void
    {
        $tree = self::tree();
        $tree['children'][1]['data']['carve.identity'] = ['id' => 'second'];
        $session = Carve::createEditorSession("First.\n\nSecond.", Opts::of([]), Opts::document($tree));
        $after = $session->update([['from' => 8, 'to' => 8, 'insert' => "New.\n\n"]]);
        self::assertSame('second', $after['ast']['children'][2]['data']['carve.identity']['id']);
        self::assertSame('carve.identity', $after['ast']['extensions'][0]['name']);
    }

    public function testWriterAndHtmlIgnoreDeclaredHostId(): void
    {
        $tree = self::tree();
        $tree['children'][0]['data']['carve.identity'] = ['id' => 'first'];
        self::assertSame('<p>First.</p>\n<p>Second.</p>', str_replace("\n", '\\n', Carve::render(Opts::doc($tree))));
        self::assertSame("First.\n\nSecond.\n", Carve::write(Opts::doc($tree)));
    }

    public function testUnpositionedColumnKeepsHostIdAfterColumnInsertion(): void
    {
        $source = "|= A |= B |\n| x | y |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'column-b'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $body = strpos($source, "\n") + 1;
        $after = $session->update([
            ['from' => 0, 'to' => 0, 'insert' => '|= N '],
            ['from' => $body, 'to' => $body, 'insert' => '| n '],
        ]);
        self::assertSame('column-b', $after['ast']['children'][0]['columns'][2]['data']['carve.identity']['id'] ?? null);
    }

    public function testPriorEnvelopeCarriesHostId(): void
    {
        $tree = self::tree('First.');
        $tree['children'][0]['data']['carve.identity'] = ['id' => 'first'];
        $envelope = ['astVersion' => '2.0', 'document' => $tree];
        $ast = Carve::createEditorSession('First.', Opts::of([]), Opts::document($envelope))->snapshot()['ast'];
        self::assertSame('first', $ast['children'][0]['data']['carve.identity']['id'] ?? null);
    }

    public function testReplacingTableDoesNotReuseColumnHostId(): void
    {
        $source = "|= A |= B |\n| x | y |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'old-column'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $after = $session->update([['from' => 0, 'to' => strlen($source), 'insert' => "|= C |= D |\n| z | w |\n"]]);
        self::assertNull($after['ast']['children'][0]['columns'][1]['data']['carve.identity'] ?? null);
    }

    public function testReplacingTableExceptFinalDelimiterDropsColumnHostId(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'old-b'];
        $after = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree))->update([
            ['from' => 0, 'to' => 8, 'insert' => '| c | d '],
        ]);
        self::assertNull($after['ast']['children'][0]['columns'][1]['data']['carve.identity'] ?? null);
    }

    public function testHostIdSurvivesIncrementalThenFullReparse(): void
    {
        $source = "First.\n\nSecond.\n";
        $tree = self::tree($source);
        $tree['children'][1]['data']['carve.identity'] = ['id' => 'second'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $session->update([['from' => 1, 'to' => 2, 'insert' => 'x']]);
        $after = $session->update([['from' => 0, 'to' => 0, 'insert' => "Intro.\n\n"]]);
        self::assertSame('second', $after['ast']['children'][2]['data']['carve.identity']['id'] ?? null);
    }

    public function testPriorTreeForAnotherSourceIsRejected(): void
    {
        $tree = self::tree();
        $tree['children'][1]['data']['carve.identity'] = ['id' => 'second'];
        $this->expectException(InvalidArgumentException::class);
        Carve::createEditorSession("Inserted.\n\nFirst.\n\nSecond.", Opts::of([]), Opts::document($tree));
    }

    public function testNumericLookingPriorTextMustMatchExactly(): void
    {
        $tree = self::tree('01');
        $tree['children'][0]['children'][0]['data']['carve.identity'] = ['id' => 'text'];
        $this->expectException(InvalidArgumentException::class);
        Carve::createEditorSession('1', Opts::of([]), Opts::document($tree));
    }

    public function testColumnHostIdSurvivesCellContentEdit(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'column-b'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $at = strpos($source, 'b');
        $after = $session->update([['from' => $at, 'to' => $at + 1, 'insert' => 'c']]);
        self::assertSame('column-b', $after['ast']['children'][0]['columns'][1]['data']['carve.identity']['id'] ?? null);
    }

    public function testAdjacentChangesReplacingTableDropColumnHostId(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'old-b'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $after = $session->update([
            ['from' => 0, 'to' => 5, 'insert' => '| c |'],
            ['from' => 5, 'to' => 9, 'insert' => ' d |'],
        ]);
        self::assertNull($after['ast']['children'][0]['columns'][1]['data']['carve.identity'] ?? null);
    }

    public function testInsertedTableDoesNotReceiveEditedOldTablesColumnHostId(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'old-b'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $after = $session->update([
            ['from' => 0, 'to' => 0, 'insert' => "| c | d |\n\n"],
            ['from' => 6, 'to' => 7, 'insert' => 'e'],
        ]);
        self::assertNull($after['ast']['children'][0]['columns'][1]['data']['carve.identity'] ?? null);
        self::assertSame('old-b', $after['ast']['children'][1]['columns'][1]['data']['carve.identity']['id'] ?? null);
    }

    public function testColumnInsertionDoesNotDuplicateHostId(): void
    {
        $source = "| a |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][0]['data']['carve.identity'] = ['id' => 'old'];
        $after = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree))->update([
            ['from' => 1, 'to' => 1, 'insert' => ' b |'],
        ]);
        self::assertNull($after['ast']['children'][0]['columns'][0]['data']['carve.identity'] ?? null);
        self::assertSame('old', $after['ast']['children'][0]['columns'][1]['data']['carve.identity']['id'] ?? null);
        Carve::validateTree(Opts::treeInput($after['ast']));
    }

    public function testMatchedColumnIsNotOverwrittenByIndexFallback(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][0]['data']['carve.identity'] = ['id' => 'a'];
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'b'];
        $after = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree))->update([
            ['from' => 1, 'to' => 1, 'insert' => ' n |'],
            ['from' => 5, 'to' => 9, 'insert' => ''],
        ]);
        self::assertSame('a', $after['ast']['children'][0]['columns'][1]['data']['carve.identity']['id'] ?? null);
        Carve::validateTree(Opts::treeInput($after['ast']));
    }

    public function testExtensionFallbackNodeKeepsHostId(): void
    {
        $source = ':spoiler[secret]';
        $options = ['extensions' => [Spoiler::bundle()]];
        $tree = json_decode(Carve::toJson($source, Opts::of($options)), true, 512, JSON_THROW_ON_ERROR);
        $tree['extensions'][] = ['name' => 'carve.identity', 'version' => '1', 'required' => false, 'slots' => []];
        $tree['children'][0]['children'][0]['fallback'][0]['data']['carve.identity'] = ['id' => 'secret'];
        $snapshot = Carve::createEditorSession($source, Opts::of($options), Opts::document($tree))->snapshot();
        self::assertSame('secret', $snapshot['ast']['children'][0]['children'][0]['fallback'][0]['data']['carve.identity']['id'] ?? null);
    }
}

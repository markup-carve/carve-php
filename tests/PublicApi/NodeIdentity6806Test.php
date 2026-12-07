<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\EditorChange;
use MarkupCarve\Carve\Ast\EditorSnapshot;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Json\TreeError;
use MarkupCarve\Carve\Test\Support\Opts;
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

    /**
     * The snapshot's tree as decoded JSON.
     *
     * @return array<string, mixed>
     */
    private static function ast(EditorSnapshot $snapshot): array
    {
        $ast = json_decode(Carve::encodeTree($snapshot->tree), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($ast);

        return $ast;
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
        $after = $session->update([new EditorChange(8, 8, "New.\n\n")]);
        self::assertSame('second', self::ast($after)['children'][2]['data']['carve.identity']['id']);
        self::assertSame('carve.identity', self::ast($after)['extensions'][0]['name']);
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
            new EditorChange(0, 0, '|= N '),
            new EditorChange($body, $body, '| n '),
        ]);
        self::assertSame('column-b', self::ast($after)['children'][0]['columns'][2]['data']['carve.identity']['id'] ?? null);
    }

    public function testPriorEnvelopeCarriesHostId(): void
    {
        $tree = self::tree('First.');
        $tree['children'][0]['data']['carve.identity'] = ['id' => 'first'];
        $envelope = ['astVersion' => '2.0', 'document' => $tree];
        $ast = self::ast(Carve::createEditorSession('First.', Opts::of([]), Opts::document($envelope))->snapshot());
        self::assertSame('first', $ast['children'][0]['data']['carve.identity']['id'] ?? null);
    }

    public function testReplacingTableDoesNotReuseColumnHostId(): void
    {
        $source = "|= A |= B |\n| x | y |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'old-column'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $after = $session->update([new EditorChange(0, strlen($source), "|= C |= D |\n| z | w |\n")]);
        self::assertNull(self::ast($after)['children'][0]['columns'][1]['data']['carve.identity'] ?? null);
    }

    public function testReplacingTableExceptFinalDelimiterDropsColumnHostId(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'old-b'];
        $after = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree))->update([
            new EditorChange(0, 8, '| c | d '),
        ]);
        self::assertNull(self::ast($after)['children'][0]['columns'][1]['data']['carve.identity'] ?? null);
    }

    public function testHostIdSurvivesIncrementalThenFullReparse(): void
    {
        $source = "First.\n\nSecond.\n";
        $tree = self::tree($source);
        $tree['children'][1]['data']['carve.identity'] = ['id' => 'second'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $session->update([new EditorChange(1, 2, 'x')]);
        $after = $session->update([new EditorChange(0, 0, "Intro.\n\n")]);
        self::assertSame('second', self::ast($after)['children'][2]['data']['carve.identity']['id'] ?? null);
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
        $after = $session->update([new EditorChange($at, $at + 1, 'c')]);
        self::assertSame('column-b', self::ast($after)['children'][0]['columns'][1]['data']['carve.identity']['id'] ?? null);
    }

    public function testAdjacentChangesReplacingTableDropColumnHostId(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'old-b'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $after = $session->update([
            new EditorChange(0, 5, '| c |'),
            new EditorChange(5, 9, ' d |'),
        ]);
        self::assertNull(self::ast($after)['children'][0]['columns'][1]['data']['carve.identity'] ?? null);
    }

    public function testInsertedTableDoesNotReceiveEditedOldTablesColumnHostId(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'old-b'];
        $session = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree));
        $after = $session->update([
            new EditorChange(0, 0, "| c | d |\n\n"),
            new EditorChange(6, 7, 'e'),
        ]);
        self::assertNull(self::ast($after)['children'][0]['columns'][1]['data']['carve.identity'] ?? null);
        self::assertSame('old-b', self::ast($after)['children'][1]['columns'][1]['data']['carve.identity']['id'] ?? null);
    }

    public function testColumnInsertionDoesNotDuplicateHostId(): void
    {
        $source = "| a |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][0]['data']['carve.identity'] = ['id' => 'old'];
        $after = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree))->update([
            new EditorChange(1, 1, ' b |'),
        ]);
        self::assertNull(self::ast($after)['children'][0]['columns'][0]['data']['carve.identity'] ?? null);
        self::assertSame('old', self::ast($after)['children'][0]['columns'][1]['data']['carve.identity']['id'] ?? null);
        Carve::validateTree($after->tree);
    }

    public function testMatchedColumnIsNotOverwrittenByIndexFallback(): void
    {
        $source = "| a | b |\n";
        $tree = self::tree($source);
        $tree['children'][0]['columns'][0]['data']['carve.identity'] = ['id' => 'a'];
        $tree['children'][0]['columns'][1]['data']['carve.identity'] = ['id' => 'b'];
        $after = Carve::createEditorSession($source, Opts::of([]), Opts::document($tree))->update([
            new EditorChange(1, 1, ' n |'),
            new EditorChange(5, 9, ''),
        ]);
        self::assertSame('a', self::ast($after)['children'][0]['columns'][1]['data']['carve.identity']['id'] ?? null);
        Carve::validateTree($after->tree);
    }

    public function testExtensionFallbackNodeKeepsHostId(): void
    {
        $source = ':spoiler[secret]';
        $options = ['extensions' => [Spoiler::bundle()]];
        $tree = json_decode(Carve::toJson($source, Opts::of($options)), true, 512, JSON_THROW_ON_ERROR);
        $tree['extensions'][] = ['name' => 'carve.identity', 'version' => '1', 'required' => false, 'slots' => []];
        $tree['children'][0]['children'][0]['fallback'][0]['data']['carve.identity'] = ['id' => 'secret'];
        $snapshot = Carve::createEditorSession($source, Opts::of($options), Opts::document($tree))->snapshot();
        $fallback = self::ast($snapshot)['children'][0]['children'][0]['fallback'][0] ?? null;
        self::assertSame('secret', $fallback['data']['carve.identity']['id'] ?? null);
    }
}

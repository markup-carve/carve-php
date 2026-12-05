<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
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
            Carve::validateTree($tree);
            self::fail('Duplicate identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/children/1/data/carve.identity/id', $error->pointer);
        }
        $tree['children'][1]['data']['carve.identity']['id'] = '';
        try {
            Carve::validateTree($tree);
            self::fail('Empty identity was accepted.');
        } catch (TreeError $error) {
            self::assertSame('/children/1/data/carve.identity/id', $error->pointer);
        }
    }

    public function testVersionOneHasNoSlotsAndUnknownOptionalVersionIsOpaque(): void
    {
        $tree = self::tree();
        $tree['extensions'][0]['slots'] = ['extra'];
        try {
            Carve::validateTree($tree);
            self::fail('Identity slots were accepted.');
        } catch (TreeError $error) {
            self::assertSame('/extensions', $error->pointer);
        }
        $tree['extensions'][0]['slots'] = [];
        $tree['extensions'][0]['version'] = '2';
        $tree['children'][0]['data']['carve.identity'] = ['opaque' => 12];
        Carve::validateTree($tree);
    }

    public function testPriorHostIdSurvivesSiblingInsertion(): void
    {
        $tree = self::tree();
        $tree['children'][1]['data']['carve.identity'] = ['id' => 'second'];
        $session = Carve::createEditorSession("First.\n\nSecond.", [], $tree);
        $after = $session->update([['from' => 8, 'to' => 8, 'insert' => "New.\n\n"]]);
        self::assertSame('second', $after['ast']['children'][2]['data']['carve.identity']['id']);
        self::assertSame('carve.identity', $after['ast']['extensions'][0]['name']);
    }

    public function testWriterAndHtmlIgnoreDeclaredHostId(): void
    {
        $tree = self::tree();
        $tree['children'][0]['data']['carve.identity'] = ['id' => 'first'];
        self::assertSame('<p>First.</p>\n<p>Second.</p>', str_replace("\n", '\\n', Carve::render($tree)));
        self::assertSame("First.\n\nSecond.\n", Carve::write($tree));
    }
}

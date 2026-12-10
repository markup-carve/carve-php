<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class ReadonlySlotLossTest extends TestCase
{
    public function testLossInExtensionSlotMatchesArrayWriter(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'ex.box', 'version' => '1', 'required' => false, 'slots' => ['s']]],
            'children' => [
                [
                    'type' => 'block_extension',
                    'name' => 'ex.box',
                    'version' => '1',
                    'children' => [],
                    'slots' => [

                        's' => [
                            [
                                'type' => 'paragraph',
                                'dir' => 'rtl',
                                'children' => [['type' => 'text', 'value' => 'a']],
                            ],
                        ],
                    ],
                    'fallback' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'f']]]],
                ],
            ],
        ];
        $document = Carve::decodeTree((string)json_encode($tree));
        $typed = Carve::writeWithDiagnostics($document);
        $array = Writer::writeWithDiagnostics((new ReadonlyInput(kinds: true, nodeIds: false))->tree($document));

        self::assertSame($array->source, $typed->source);
        self::assertEquals($array->diagnostics, $typed->diagnostics);
        self::assertContains(
            '/children/0/slots/s/0/dir',
            array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->path, $typed->diagnostics),
        );
    }

    public function testAttributeLineFeedInExtensionSlotMatchesArrayWriter(): void
    {
        $source = "::: details \"More\"\nHidden.\n:::\n";
        $tree = json_decode(Carve::encodeTree(Carve::parse($source, Opts::of(['extensions' => [Details::bundle()]]))), true);
        self::assertIsArray($tree);
        $tree['children'][0]['slots']['body'][0]['attrs'] = ['keyValues' => [['k', "a\nb"]]];
        $document = Carve::decodeTree((string)json_encode($tree));
        $typed = Carve::writeWithDiagnostics($document);
        $array = Writer::writeWithDiagnostics((new ReadonlyInput(kinds: true, nodeIds: false))->tree($document));

        self::assertSame($array->source, $typed->source);
        self::assertEquals($array->diagnostics, $typed->diagnostics);
        self::assertContains(
            '/children/0/slots/body/0/attrs/keyValues/0/1',
            array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->path, $typed->diagnostics),
        );
    }

    public function testReferenceHrefLossInExtensionSlotMatchesArrayWriter(): void
    {
        $link = [
            'type' => 'link',
            'href' => '/b',
            'key' => 'x',
            'namespace' => 'link',
            'refForm' => 'full',
            'children' => [['type' => 'text', 'value' => 't']],
        ];
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'ex.box', 'version' => '1', 'required' => false, 'slots' => ['s']]],
            'children' => [
                [
                    'type' => 'block_extension',
                    'name' => 'ex.box',
                    'version' => '1',
                    'children' => [],
                    'slots' => ['s' => [['type' => 'paragraph', 'children' => [$link]]]],
                    'fallback' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'f']]]],
                ],
                ['type' => 'link_reference_definition', 'key' => 'x', 'namespace' => 'link', 'href' => '/a'],
            ],
        ];
        $document = Carve::decodeTree((string)json_encode($tree));
        $typed = Carve::writeWithDiagnostics($document);
        $array = Writer::writeWithDiagnostics((new ReadonlyInput(kinds: true, nodeIds: false))->tree($document));

        self::assertSame($array->source, $typed->source);
        self::assertEquals($array->diagnostics, $typed->diagnostics);
        self::assertContains(
            '/children/0/slots/s/0/children/0/href',
            array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->path, $typed->diagnostics),
        );
    }
}

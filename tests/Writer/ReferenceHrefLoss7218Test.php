<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\CarveWriteError;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class ReferenceHrefLoss7218Test extends TestCase
{
    public function testTicketTreeReportsTheSuppliedHrefWithoutPositions(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '2.0',
            'srcByteLength' => 0,
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        [
                            'type' => 'link',
                            'href' => '/b',
                            'key' => 'x',
                            'namespace' => 'link',
                            'refForm' => 'full',
                            'children' => [['type' => 'text', 'value' => 't']],
                        ],
                    ],
                ],
                ['type' => 'link_reference_definition', 'key' => 'x', 'namespace' => 'link', 'href' => '/a'],
            ],
        ];
        $written = Writer::writeWithDiagnostics($tree);

        self::assertSame("[t][x]\n\n[x]: /a\n", $written->source);
        self::assertSame([['field-unspellable', '/children/0/children/0/href']], self::entries($written->diagnostics));
    }

    public function testFirstDefinitionWinsAndSourceOnlyWriteRefuses(): void
    {
        $tree = self::tree('[t][x]' . "\n\n" . '[x]: /a' . "\n" . '[x]: /b' . "\n");
        $tree['children'][0]['children'][0]['href'] = '/b';
        $written = Writer::writeWithDiagnostics($tree);

        self::assertSame("[t][x]\n\n[x]: /a\n\n[x]: /b\n", $written->source);
        self::assertSame([['field-unspellable', '/children/0/children/0/href']], self::entries($written->diagnostics));
        $this->expectException(CarveWriteError::class);
        Writer::write($tree);
    }

    public function testUnresolvedAndSiblingReferencesReportTheirOwnPaths(): void
    {
        $tree = self::tree('[a][x] [b][x]' . "\n");
        $tree['children'][0]['children'][0]['href'] = '/b';
        $tree['children'][0]['children'][2]['href'] = '/b';

        self::assertSame([
            ['field-unspellable', '/children/0/children/0/href'],
            ['field-unspellable', '/children/0/children/2/href'],
        ], self::entries(Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    public function testAHeadingReferenceChecksTheWrittenTarget(): void
    {
        $tree = self::tree("# Heading\n\n[t][Heading]\n");
        self::assertSame([], Writer::writeWithDiagnostics($tree)->diagnostics);
        $tree['children'][1]['children'][0]['href'] = '/other';

        self::assertSame([
            ['field-unspellable', '/children/1/children/0/href'],
        ], self::entries(Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    public function testStaleHeadingIdDoesNotHideTheWrittenTarget(): void
    {
        $tree = self::tree("# Old\n\n[t][Old]\n");
        $tree['children'][0]['children'][0]['value'] = 'New';
        $tree['children'][1]['children'][0]['key'] = 'New';

        self::assertSame([
            ['field-unspellable', '/children/1/children/0/href'],
        ], self::entries(Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    public function testExternalDefinitionKeysKeepFragmentContext(): void
    {
        $tree = self::tree("[t][x]\n\n[x]: /a\n");
        array_pop($tree['children']);
        $written = Writer::writeWithDiagnostics($tree, options: ['linkKeys' => ['x' => true]]);

        self::assertSame([], $written->diagnostics);
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source): array
    {
        $tree = json_decode(Carve::toJson($source), true);
        self::assertIsArray($tree);

        return $tree;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{string, string|null}>
     */
    private static function entries(array $diagnostics): array
    {
        return array_map(static fn ($entry): array => [$entry->code, $entry->path], $diagnostics);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class CollapsedKeyAlignment7336Test extends TestCase
{
    public function testOmittedEmptyTextDoesNotInventAReferenceKeyLoss(): void
    {
        $tree = TreeEncoder::decodedForWriter(Engine::parse("[a][][b][]\n"));
        array_unshift($tree['children'][0]['children'], ['type' => 'text', 'value' => '']);

        $result = Writer::writeWithDiagnostics($tree, readsSupplied: false);

        self::assertSame("[a][][b][]\n", $result->source);
        self::assertSame(
            ['/children/0/children/0/value'],
            array_map(static fn ($entry): ?string => $entry->path, $result->diagnostics),
        );
    }

    public function testMergedAdjacentTextDoesNotInventAReferenceKeyLoss(): void
    {
        $tree = TreeEncoder::decodedForWriter(Engine::parse("x[a][][b][]\n"));
        array_splice($tree['children'][0]['children'], 1, 0, [['type' => 'text', 'value' => 'y']]);

        $result = Writer::writeWithDiagnostics($tree, readsSupplied: false);

        self::assertSame("xy[a][][b][]\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testMergedTextStillFindsARealReferenceKeyLoss(): void
    {
        $tree = TreeEncoder::decodedForWriter(Engine::parse("x[a][][b][]\n"));
        array_splice($tree['children'][0]['children'], 1, 0, [['type' => 'text', 'value' => 'y']]);
        $tree['children'][0]['children'][2]['key'] = 'other';

        $result = Writer::writeWithDiagnostics($tree, readsSupplied: false);

        self::assertSame("xy[a][][b][]\n", $result->source);
        self::assertSame(
            ['/children/0/children/2/key'],
            array_map(static fn ($entry): ?string => $entry->path, $result->diagnostics),
        );
    }

    public function testCaptionReferenceKeyLossIsReported(): void
    {
        foreach (["| a |\n|= h |\n^ [b][] cap\n", "![a](x)\n^ cap [b][]\n"] as $source) {
            $tree = TreeEncoder::decodedForWriter(Engine::parse($source));
            $caption = &$tree['children'][0]['caption']['children'][0]['children'];
            $linkIndex = ($caption[0]['type'] ?? null) === 'link' ? 0 : 1;
            $caption[$linkIndex]['key'] = 'different';
            unset($caption);

            $result = Writer::writeWithDiagnostics($tree, readsSupplied: false);

            self::assertSame($source, $result->source);
            self::assertContains(
                '/children/0/caption/children/0/children/' . $linkIndex . '/key',
                array_map(static fn ($entry): ?string => $entry->path, $result->diagnostics),
            );
        }
    }
}

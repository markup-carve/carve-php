<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use MarkupCarve\Carve\Writer\CarveWriteError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Both directions on readonly nodes (carve-php#6658, stage PM1).
 */
final class ReadonlyBridgeTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "== Café\n\nSee [[Café]] and a note.[^n]\n\n[^n]: The note.\n";

    public function testATreeWithoutParseOriginRendersAsTheParseResultDoes(): void
    {
        $parsed = Carve::parse(self::SOURCE);
        $renderer = new ProseMirrorRenderer();

        $this->assertSame(
            $renderer->renderJson($parsed),
            $renderer->renderJson(Carve::decodeTree(Carve::encodeTree($parsed))),
        );
    }

    public function testATreeParsedWithOtherHeadingIdsIsResolvedWithTheDefaultOnes(): void
    {
        $off = Carve::parse(self::SOURCE, new Options(headingIds: HeadingIds::Off));
        $renderer = new ProseMirrorRenderer();

        $this->assertSame($renderer->renderJson(Carve::parse(self::SOURCE)), $renderer->renderJson($off));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refusedTrees(): array
    {
        return [
            'unknown type' => [['type' => 'nonsense']],
            'no type' => [['children' => []]],
            'level of the wrong type' => [['type' => 'heading', 'level' => 'x', 'children' => []]],
            'block in a paragraph' => [['type' => 'paragraph', 'children' => [['type' => 'paragraph', 'children' => []]]]],
        ];
    }

    /**
     * @param array<string, mixed> $node
     */
    #[DataProvider('refusedTrees')]
    public function testAHostTreeNoReadonlyNodeHoldsIsReportedAsUnspellable(array $node): void
    {
        $mapping = ['nodes' => ['hostBlock' => ['toTree' => static fn (): array => $node, 'fromTree' => static fn (): null => null]]];
        $doc = ['type' => 'doc', 'content' => [['type' => 'hostBlock']]];
        $bridge = new ProseMirrorToCarve($mapping);

        $written = $bridge->convertWithDiagnostics($doc);
        $this->assertSame("\n", $written->source);
        $this->assertCount(1, $written->diagnostics);

        $this->expectException(CarveWriteError::class);
        $this->expectExceptionMessage('structure-unspellable');
        $bridge->convert($doc);
    }

    public function testTheNodesAroundAnUnholdableHostNodeAreWrittenWithTheirOwnPaths(): void
    {
        $bad = ['type' => 'heading', 'level' => 'x', 'children' => []];
        $mapping = ['nodes' => ['hostBlock' => ['toTree' => static fn (): array => $bad, 'fromTree' => static fn (): null => null]]];
        $text = static fn (string $value): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $value]]];
        $doc = ['type' => 'doc', 'content' => [$text('a'), ['type' => 'hostBlock'], $text('b'), ['type' => 'hostBlock']]];

        $written = (new ProseMirrorToCarve($mapping))->convertWithDiagnostics($doc);
        $this->assertSame("a\n\nb\n", $written->source);
        $this->assertSame(
            ['structure-unspellable /children/1', 'structure-unspellable /children/3'],
            array_map(static fn ($d): string => $d->code . ' ' . $d->path, $written->diagnostics),
        );
    }

    public function testAnIntegralJsonNumberIsTheInteger(): void
    {
        $doc = '{"type":"doc","content":[{"type":"heading","attrs":{"level":2.0},"content":[{"type":"text","text":"x"}]}]}';

        $this->assertSame("== x\n", (new ProseMirrorToCarve())->convert($doc));
    }
}

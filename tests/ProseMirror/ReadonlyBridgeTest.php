<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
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
    public function testAHostCallbackCannotReturnAnArrayTree(array $node): void
    {
        $mapping = ['nodes' => ['hostBlock' => MappingEntry::custom(toTree: static fn (): array => $node)]];
        $doc = ['type' => 'doc', 'content' => [['type' => 'hostBlock']]];
        $bridge = new ProseMirrorToCarve($mapping);

        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('must return a typed block node, not an array');
        $bridge->convert($doc);
    }

    public function testArrayReturnIsAlsoRefusedByTheDiagnosticsPath(): void
    {
        $bad = ['type' => 'heading', 'level' => 'x', 'children' => []];
        $mapping = ['nodes' => ['hostBlock' => MappingEntry::custom(toTree: static fn (): array => $bad)]];
        $text = static fn (string $value): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $value]]];
        $doc = ['type' => 'doc', 'content' => [$text('a'), ['type' => 'hostBlock'], $text('b'), ['type' => 'hostBlock']]];

        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('must return a typed block node, not an array');
        (new ProseMirrorToCarve($mapping))->convertWithDiagnostics($doc);
    }

    public function testAnIntegralJsonNumberIsTheInteger(): void
    {
        $doc = '{"type":"doc","content":[{"type":"heading","attrs":{"level":2.0},"content":[{"type":"text","text":"x"}]}]}';

        $this->assertSame("== x\n", (new ProseMirrorToCarve())->convert($doc));
    }
}

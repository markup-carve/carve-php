<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Layout;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-L-001, C2-A-138: `parseWithLayout()` without positions gives the layout record of the source and the tree a parse
 * without positions gives, on the typed parse.
 */
final class UnplacedLayoutTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function sources(): array
    {
        return [
            'quote' => ["> a\n", []],
            'list and code' => ["- a\n  b\n\n```\nx\n```\n", []],
            'captioned block' => ["{.c}\nText.\n^ Cap.\n", []],
            'snippet use' => ["{\$s}: *x*\n\n{{ \$s }}\n", []],
            'claimed tabs' => [":::: tabs\n::: tab \"A\"\n= In\n:::\n::::\n", ['extensions' => ['carve.tabs']]],
            'claimed fence' => ["{#f}\n```mermaid\nx\n```\n^ Figure #: c\n", ['extensions' => ['carve.fencedRender.mermaid']]],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $map
     */
    #[DataProvider('sources')]
    public function testATreeWithoutPositionsKeepsTheLayoutOfTheSource(string $source, array $map): void
    {
        $options = Opts::of($map);
        $unplaced = Carve::parseWithLayout($source, $options, positions: false);
        $placed = Carve::parseWithLayout($source, $options);

        self::assertSame($placed->layout->jsonSerialize(), $unplaced->layout->jsonSerialize());
        self::assertSame(TypedTree::json(Carve::parse($source, $options, false)), TypedTree::json($unplaced->tree));
        self::assertSame(
            json_encode($placed->diagnostics, JSON_THROW_ON_ERROR),
            json_encode($unplaced->diagnostics, JSON_THROW_ON_ERROR),
        );
    }
}

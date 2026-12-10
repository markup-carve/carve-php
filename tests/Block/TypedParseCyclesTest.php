<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\EngineOptions as Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WeakReference;

final class TypedParseCyclesTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'table' => ["| a | b |\n| c | d |\n"],
            'nested containers' => ["> - item *x*\n>   - inner [l](u)\n>\n> ::: note\n> body\n> :::\n"],
            'footnote' => ["text[^1]\n\n[^1]: note `c`\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testParseFreesItsTreeWithoutTheCollector(string $source): void
    {
        $tree = (new TypedParse(Options::from([], ['parse', 'resolve'])))->withLayout($source)->tree;
        $refs = [];
        $stack = [$tree];
        while ($stack !== []) {
            $node = array_pop($stack);
            $refs[] = WeakReference::create($node);
            foreach (property_exists($node, 'children') ? $node->children : [] as $child) {
                $stack[] = $child;
            }
        }
        self::assertGreaterThan(3, count($refs));
        unset($tree, $node, $stack, $child);

        $alive = array_filter($refs, static fn (WeakReference $ref): bool => $ref->get() !== null);
        self::assertSame([], $alive);
    }
}

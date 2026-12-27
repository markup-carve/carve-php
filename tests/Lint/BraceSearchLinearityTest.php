<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Lint\Context;
use MarkupCarve\Carve\Lint\NodeRulesB;
use MarkupCarve\Carve\Lint\Support;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BraceSearchLinearityTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function blocks(): array
    {
        return [
            'strong text without an opener' => ['*a*'],
            'an opener without a closer' => ['*a {_b*'],
        ];
    }

    /**
     * A search that leaves its node reads the text behind the block again for every node.
     */
    #[DataProvider('blocks')]
    public function testABraceSearchStaysInItsNode(string $block): void
    {
        $document = Carve::parse($block . "\n");
        $excess = Linearity::excess(
            self::rule($document, $block . "\n"),
            self::rule($document, $block . "\n\n" . str_repeat('x', 4_000_000)),
            1,
        );

        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    /**
     * @return \Closure(): void Runs the rule 500 times on the text node of the first block.
     */
    private static function rule(Document $document, string $source): Closure
    {
        $context = new Context($source, [], []);
        $path = '';
        $node = $document;
        for ($depth = 0; $depth < 3; $depth++) {
            $parent = $path;
            $path .= '/children/0';
            $node = Support::kids($node)[0];
            $context->layout->register($path, $node, 0, $parent);
            $context->nodeTypes[$path] = $node->type()->value;
        }
        self::assertSame(['paragraph', 'strong', 'text'], array_values($context->nodeTypes));
        self::assertNotNull(Support::bounds($node));

        return static function () use ($context, $node, $path): void {
            for ($i = 0; $i < 500; $i++) {
                $context->closerStarts = [];
                NodeRulesB::bracedSpanAsText($node, $path, $context);
            }
        };
    }
}

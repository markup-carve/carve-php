<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Extensions::same() compares every node property besides `children` and `f`.
 */
final class ExtensionsSameTest extends TestCase
{
    public function testCopyIsSame(): void
    {
        $node = Node::span(NodeType::Paragraph, 0, 5);
        $node->layout = ['blankLinesAfter' => 1];

        self::assertTrue(Extensions::same(Extensions::copy($node), $node));
    }

    /**
     * @return array<string, array{\Closure(\MarkupCarve\Carve\Node): void}>
     */
    public static function changes(): array
    {
        return [
            'start' => [
                static function (Node $n): void {
                    $n->start = 1;
                },
            ],
            'end' => [
                static function (Node $n): void {
                    $n->end = 4;
                },
            ],
            'ownStart' => [
                static function (Node $n): void {
                    $n->ownStart = 2;
                },
            ],
            'lines' => [
                static function (Node $n): void {
                    $n->lines = [0, 5];
                },
            ],
            'file' => [
                static function (Node $n): void {
                    $n->file = 'part.crv';
                },
            ],
            'includeChain' => [
                static function (Node $n): void {
                    $n->includeChain = ['part.crv'];
                },
            ],
            'noteDefinition' => [
                static function (Node $n): void {
                    $n->noteDefinition = Node::of(NodeType::Footnote);
                },
            ],
            'linkDefinition' => [
                static function (Node $n): void {
                    $n->linkDefinition = Node::of(NodeType::LinkReferenceDefinition);
                },
            ],
            'slotView' => [
                static function (Node $n): void {
                    $n->slotView = true;
                },
            ],
            'sourceName' => [
                static function (Node $n): void {
                    $n->sourceName = 'main.crv';
                },
            ],
            'layout' => [
                static function (Node $n): void {
                    $n->layout = ['blankLinesAfter' => 2];
                },
            ],
            'includeSources' => [
                static function (Node $n): void {
                    $n->includeSources = ['part.crv' => 'Text.'];
                },
            ],
            'treePos' => [
                static function (Node $n): void {
                    $n->treePos = '/children/0';
                },
            ],
        ];
    }

    #[DataProvider('changes')]
    public function testChangedPropertyIsNotSame(Closure $change): void
    {
        $node = Node::span(NodeType::Paragraph, 0, 5);
        $node->layout = ['blankLinesAfter' => 1];
        $copy = Extensions::copy($node);
        $change($copy);

        self::assertFalse(Extensions::same($copy, $node));
    }
}

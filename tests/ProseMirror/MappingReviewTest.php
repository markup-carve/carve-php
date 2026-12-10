<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use PHPUnit\Framework\TestCase;

final class MappingReviewTest extends TestCase
{
    public function testCaptionedCallbacksShareOneUncaptionedNode(): void
    {
        $seen = [];
        $first = function (Node $node) use (&$seen): ?array {
            if ($node instanceof BlockQuote) {
                $seen[] = $node;
            }

            return null;
        };
        $second = function (Node $node) use (&$seen): ?array {
            if (!$node instanceof BlockQuote) {
                return null;
            }
            $seen[] = $node;

            return ['type' => 'hostQuote'];
        };
        $mapping = [
            'nodes' => [
                'first' => MappingEntry::custom(fromTree: $first),
                'second' => MappingEntry::custom(fromTree: $second),
            ],
        ];

        (new ProseMirrorRenderer($mapping))->renderSource("> a\n^ b\n");

        self::assertCount(2, $seen);
        self::assertSame($seen[0], $seen[1]);
    }

    public function testDeclaredErrorsEscapeMappingNames(): void
    {
        $invalid = [
            'a/b' => [MappingEntry::declared('bad', 'x'), '/mapping/nodes/a~1b'],
            'a~b' => [MappingEntry::declared('span', 'x', ['id']), '/mapping/nodes/a~0b'],
        ];
        foreach ($invalid as $name => [$entry, $expected]) {
            try {
                new ProseMirrorRenderer(['nodes' => [$name => $entry]]);
                self::fail('Invalid mapping accepted: ' . $name);
            } catch (CarveOptionError $error) {
                self::assertSame($expected, $error->path);
            }
        }
    }
}

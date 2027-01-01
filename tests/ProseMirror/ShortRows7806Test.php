<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-172 to C2-B-174: an editor table whose row ends in front of a row span keeps the count and takes no marks, which
 * would contradict it.
 */
final class ShortRows7806Test extends TestCase
{
    public function testARowInTheSpanIsTooShortToReachIt(): void
    {
        $document = self::table([['a', 'b', ['c', 4]], ['d', 'e'], ['f'], ['g', 'h']]);

        $tree = (new ProseMirrorToCarve())->toTree($document);

        self::assertSame([4], self::rowspans($tree));
        self::assertSame([], self::marks($tree));
        self::assertEquals($tree, Carve::decodeTree(Carve::encodeTree($tree)));
        $written = (new ProseMirrorToCarve())->convertWithDiagnostics($document);
        self::assertSame("| a | b | c |\n| d | e | ^ |\n| f |\n| g | h | |\n", $written->source);
        self::assertCount(1, $written->diagnostics);
        self::assertSame('/children/0/children/0/children/0/children/2/rowspan', $written->diagnostics[0]->path);
    }

    public function testRowsThatReachTheSpanKeepItsMarks(): void
    {
        $tree = (new ProseMirrorToCarve())->toTree(self::table([['a', ['b', 3]], ['c'], ['d']]));

        self::assertSame([3], self::rowspans($tree));
        self::assertSame(['rowspan', 'rowspan'], self::marks($tree));
    }

    /**
     * @param list<list<array{string, int}|string>> $rows
     *
     * @return array<string, mixed>
     */
    private static function table(array $rows): array
    {
        $cell = static fn (string $text, int $rowspan): array => [
            'type' => 'tableCell',
            'attrs' => ['colspan' => 1, 'rowspan' => $rowspan],
            'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
        ];
        $content = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $entry) {
                $cells[] = is_array($entry) ? $cell(...$entry) : $cell($entry, 1);
            }
            $content[] = ['type' => 'tableRow', 'content' => $cells];
        }

        return ['type' => 'doc', 'content' => [['type' => 'table', 'content' => $content]]];
    }

    /**
     * @return list<int>
     */
    private static function rowspans(Node $tree): array
    {
        $counts = [];
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof TableCell && $node->rowspan !== null) {
                $counts[] = $node->rowspan;
            }
        }

        return $counts;
    }

    /**
     * @return list<string>
     */
    private static function marks(Node $tree): array
    {
        $marks = [];
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof TableCell && $node->span !== null) {
                $marks[] = $node->span->value;
            }
        }

        return $marks;
    }
}

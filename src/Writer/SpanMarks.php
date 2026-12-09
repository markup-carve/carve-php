<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * C2-W-145: a span count that no mark cell covers, as an import or a bridge gives it (C2-A-093), is written with the
 * marks a parse reads back as that count. The rows are written from cells with the marks added; an added mark keeps
 * the path of its covering cell, so a loss names the supplied tree.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SpanMarks
{
    /**
     * @param array<string, array<array{0: \MarkupCarve\Carve\Ast\Node|array<DecodedValue>, 1: string}>> $rows The cells
     *   of each changed row, by row path.
     * @param array<string> $unspelled The paths of the cells whose row span has no spelling.
     */
    private function __construct(public readonly array $rows, public readonly array $unspelled)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     *
     * @return self|null
     */
    public static function of(NodeRead $read, Node|array $node, string $path): ?self
    {
        $walk = new SpanMarksWalk($read);
        if (!$walk->implicit($node)) {
            return null;
        }
        $walk->table($node, $path);

        return new self($walk->rows, $walk->unspelled);
    }
}

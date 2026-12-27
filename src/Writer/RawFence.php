<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-B-225: whether a raw block has a fence. One without is written as text.
 *
 * @internal
 */
final class RawFence
{
    /**
     * Whether `$node` is a raw block with a format that opens no raw fence.
     */
    public static function isText(Node $node): bool
    {
        if (!$node instanceof RawBlock) {
            return false;
        }
        $opener = explode("\n", str_repeat(Shape::TICK, Shape::CODE_MIN) . Shape::RAW_FORMAT . $node->format)[0];

        return LineShapes::codeFence($opener, 0, strlen($opener))?->raw === null;
    }

    /**
     * `$line` with a backslash where it reads as a fence.
     */
    public static function escaped(string $line): string
    {
        $lead = strspn($line, " \t");
        if ($lead === strlen($line) || !LineShapes::isFenceLine($line, $lead, strlen($line))) {
            return $line;
        }

        return substr($line, 0, $lead) . Atom::ESCAPE . substr($line, $lead);
    }
}

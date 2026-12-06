<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Text;

/**
 * Plain text of the inline kinds the direct typed scanner currently closes.
 *
 * @internal
 */
final class TypedPlainText
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @throws \LogicException
     */
    public function of(array $children): string
    {
        $plain = '';
        foreach ($children as $child) {
            $plain .= match (true) {
                $child instanceof Text, $child instanceof Code => $child->value,
                $child instanceof Strong, $child instanceof Emphasis => $this->of($child->children),
                $child instanceof SoftBreak, $child instanceof HardBreak => ' ',
                $child instanceof NonBreakingSpace => "\u{00A0}",
                default => throw new LogicException('Typed heading text needs inline pairing closure'),
            };
        }

        return $plain;
    }
}

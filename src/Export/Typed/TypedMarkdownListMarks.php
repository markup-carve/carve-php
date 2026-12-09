<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\OrderedDelimiter;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;

/**
 * The Markdown list marker of a list, and the one a list right after a list with the same marker takes.
 *
 * @internal
 */
final class TypedMarkdownListMarks
{
    public function of(ListNode $node): string
    {
        $marker = $node->marker;
        if ($marker instanceof ListNodeMarkerOrdered) {
            return $marker->delimiter === OrderedDelimiter::Parenthesis ? ')' : '.';
        }

        return $marker instanceof ListNodeMarkerBullet && $marker->char === BulletChar::Asterisk ? '*' : '-';
    }

    public function alternate(string $mark): string
    {
        return match ($mark) {
            '.' => ')',
            ')' => '.',
            '-' => '*',
            default => '-',
        };
    }
}

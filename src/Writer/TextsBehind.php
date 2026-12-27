<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * What stands behind an inline node at the end of its line.
 *
 * @internal
 */
final readonly class TextsBehind
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * The index of the first node from `$at` on that is no empty text without attributes.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    public function pastEmpty(array $nodes, int $at): int
    {
        while (($nodes[$at] ?? null) instanceof Text && $nodes[$at]->value === '' && BraceBlock::of($nodes[$at]) === '') {
            $at++;
        }

        return $at;
    }

    /**
     * Whether the text that starts at `$at` opens with a CR that its line feed takes, over empty texts and in small caps.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    public function openWithCrLf(array $nodes, int $at): bool
    {
        $at = $this->pastEmpty($nodes, $at);
        $node = $nodes[$at] ?? null;
        if ($node instanceof SmallCaps) {
            return $this->openWithCrLf($this->read->childList($node), 0);
        }
        if (!$node instanceof Text || preg_match('/^\r[ \t]*(\n|$)/D', $node->value, $match) !== 1) {
            return false;
        }
        $behind = $nodes[$at + 1] ?? null;

        return $match[1] !== '' || ($behind instanceof Text && str_starts_with($behind->value, "\n"));
    }
}

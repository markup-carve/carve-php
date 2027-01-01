<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-124: a paragraph, heading or term that differs from its read-back by one symbol, tag or mention, whose
 * spelling reads as text, did read back itself. The loss is that of the child.
 *
 * @internal
 */
final readonly class ChildReadAsText
{
    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node): bool $equal
     */
    public function __construct(private NodeRead $read, private Closure $equal)
    {
    }

    /**
     * @return int|null The index of the child; null where the block differs otherwise.
     */
    public function in(Node $expected, Node $read): ?int
    {
        $nodes = array_values($this->read->childList($expected));
        $back = array_values($this->read->childList($read));
        $from = 0;
        while (isset($nodes[$from], $back[$from]) && ($this->equal)($nodes[$from], $back[$from])) {
            $from++;
        }
        $end = count($nodes);
        $shift = count($back) - $end;
        while ($end > $from && $end + $shift > $from && ($this->equal)($nodes[$end - 1], $back[$end + $shift - 1])) {
            $end--;
        }
        $text = $back[$from] ?? null;
        if ($end + $shift !== $from + 1 || !$text instanceof Text) {
            return null;
        }
        [$at, $before, $after] = [null, '', ''];
        for ($i = $from; $i < $end; $i++) {
            if (!$nodes[$i] instanceof Text) {
                if ($at !== null) {
                    return null;
                }
                $at = $i;
            } elseif ($at === null) {
                $before .= $nodes[$i]->value;
            } else {
                $after .= $nodes[$i]->value;
            }
        }

        $name = $at === null ? null : $this->name($nodes[$at]);
        $isText = $name !== null && $name !== '' && str_starts_with($text->value, $before) && str_ends_with($text->value, $after)
            && str_contains(substr($text->value, strlen($before), -strlen($after) ?: null), $name);

        return $isText ? $at : null;
    }

    /**
     * The characters of a node that a letter or a character in its name turns into text. They tell its text from that of
     * another block, which the comparison can meet where a loss splits a block.
     */
    private function name(Node $node): ?string
    {
        return match (true) {
            $node instanceof Symbol, $node instanceof Tag => $node->name,
            $node instanceof Mention => $node->target,
            default => null,
        };
    }
}

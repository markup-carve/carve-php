<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use function ctype_punct;
use function is_int;

/**
 * C2-I-104: the neighbor behind a straight quote of the text run being read, as `QuoteRule` reads it.
 *
 * @internal
 */
final class QuoteNeighbor
{
    private int $runEnd = -1;

    private int $behindRun = -1;

    public function __construct(private readonly Scanner $sc)
    {
    }

    /**
     * Enters the text run that ends at `$end`; the item behind it is `$items[$k]`.
     *
     * @param array<int, array<mixed>> $items
     * @param int $k
     * @param int $end
     */
    public function enter(array $items, int $k, int $end): void
    {
        $this->runEnd = $end;
        // The end of the content, or the closing mark or bracket behind the list.
        $this->behindRun = -1;
        $last = $this->sc->t[$end - 1] ?? '';
        if ($last !== '"' && $last !== "'") {
            return;
        }
        // C2-I-026: a comment is transparent.
        while (($items[$k][1] ?? null) instanceof InlineBuilder && $items[$k][1]->kind === NodeType::Comment) {
            $k++;
        }
        if (isset($items[$k])) {
            [$form, $node, $start] = $items[$k];
            $this->behindRun = $form === Scanner::TEXT && is_int($start)
                ? $this->character($start) : $this->node($node instanceof InlineBuilder ? $node->kind : null);
        }
    }

    /**
     * The neighbor of a quote that ends at `$i`.
     */
    public function after(int $i): int
    {
        return $i < $this->runEnd ? $this->character($i) : $this->behindRun;
    }

    private function node(?NodeType $kind): int
    {
        return match ($kind) {
            NodeType::SoftBreak, NodeType::HardBreak, NodeType::NonBreakingSpace => 0x20,
            default => QuoteRule::NODE,
        };
    }

    /**
     * The character of the text at `$i`, without the backslash that escapes it (C2-I-010).
     */
    private function character(int $i): int
    {
        $t = $this->sc->t;
        $escape = $t[$i] === '\\' && isset($t[$i + 1]) && ctype_punct($t[$i + 1]);

        return Chars::at($t, $escape ? $i + 1 : $i);
    }
}

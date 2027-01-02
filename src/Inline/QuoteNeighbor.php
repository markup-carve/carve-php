<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use function ctype_punct;
use function is_int;

/**
 * The neighbor behind the text run being read: behind a straight quote as `QuoteRule` reads it (C2-I-104), and behind
 * a sign run, where only text counts (C2-I-117).
 *
 * @internal
 */
final class QuoteNeighbor
{
    /**
     * @var array<string, bool>
     */
    private const SIGN_ENDS = ['=' => true, '-' => true];

    private int $runEnd = -1;

    private int $behindRun = -1;

    private int $textBehindComments = -1;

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
        $this->textBehindComments = -1;
        $last = $this->sc->t[$end - 1] ?? '';
        $quote = $last === '"' || $last === "'";
        if (!$quote && !isset(self::SIGN_ENDS[$last])) {
            return;
        }
        // C2-I-026: a comment is transparent.
        $directly = $k;
        while (($items[$k][1] ?? null) instanceof InlineBuilder && $items[$k][1]->kind === NodeType::Comment) {
            $k++;
        }
        if (isset($items[$k])) {
            [$form, $node, $start] = $items[$k];
            if (!$quote) {
                $this->textBehindComments = $k > $directly && $form === Scanner::TEXT && is_int($start) ? $start : -1;

                return;
            }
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

    /**
     * C2-I-117: the character of the same text behind a sign run that ends at `$i`, or -1.
     */
    public function textAfter(int $i): int
    {
        $at = $i < $this->runEnd ? $i : $this->textBehindComments;

        return $at < 0 ? -1 : Chars::at($this->sc->t, $at);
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

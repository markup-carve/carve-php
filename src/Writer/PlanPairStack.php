<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The opener stack of one delimiter pairing pass over a leaf's tokens.
 *
 * @phpstan-type Entry array{token: int, cls: int, below: int, slash: int, star: int}
 *
 * @internal
 */
final class PlanPairStack
{
    /**
     * @var array<int, Entry>
     */
    private array $entries = [];

    /**
     * @var array<int, int>
     */
    private array $top;

    private int $floor = -1;

    private int $lastSlash = -1;

    private int $lastStar = -1;

    private int $live = 0;

    public bool $demoted = false;

    public int $fullAt = -1;

    public int $peak = 0;

    private function __construct(public readonly PlanTokens $tokens)
    {
        $this->top = array_fill(0, PlanPairs::BARRIER, -1);
    }

    public static function pairAll(PlanTokens $tokens): self
    {
        $stack = new self($tokens);
        for ($at = 0, $count = count($tokens); $at < $count; $at++) {
            $kind = $stack->tokens[$at]->kind;
            if ($kind === PlanPairs::DELIMITER) {
                $stack->bareDelimiter($at);
            } elseif ($kind === PlanPairs::BRACED_OPEN) {
                $stack->braceOpener($at);
            } elseif ($kind === PlanPairs::BRACED_CLOSE) {
                $stack->bracedCloser($at);
            } elseif ($kind === PlanPairs::ENTER) {
                $stack->enter($at);
            } elseif (!$stack->demoted) {
                $stack->leave();
            }
        }

        return $stack;
    }

    /**
     * @param int $below
     * @param int $cls
     * @param int $token
     */
    private function push(int $token, int $cls, int $below): int
    {
        $this->entries[] = [
            'token' => $token,
            'cls' => $cls,
            'below' => $below,
            'slash' => $this->lastSlash,
            'star' => $this->lastStar,
        ];
        $this->live++;
        $this->peak = max($this->peak, $this->live);
        if ($this->live >= PlanPairs::DEPTH_CAP && $this->fullAt < 0) {
            $this->fullAt = $this->tokens[$token]->start;
        }

        return count($this->entries) - 1;
    }

    /**
     * @param int $at
     */
    private function unlink(int $at): void
    {
        $entry = $this->entries[$at];
        $this->top[$entry['cls']] = $entry['below'];
        $this->live--;
    }

    /**
     * @param int $at
     */
    private function removeAbove(int $at): void
    {
        for ($entry = count($this->entries) - 1; $entry > $at; $entry--) {
            if ($this->entries[$entry]['cls'] !== PlanPairs::DEAD) {
                $this->unlink($entry);
            }
        }
        $last = count($this->entries) - 1;
        while ($last > $at) {
            array_pop($this->entries);
            $last--;
        }
    }

    private function pop(): void
    {
        array_pop($this->entries);
        $last = count($this->entries) - 1;
        while ($last >= 0 && $this->entries[$last]['cls'] === PlanPairs::DEAD) {
            array_pop($this->entries);
            $last--;
        }
    }

    /**
     * @param int $token
     * @param int $at
     */
    private function closeEntry(int $at, int $token): void
    {
        $opener = $this->entries[$at]['token'];
        $this->removeAbove($at);
        $this->unlink($at);
        $this->pop();
        $open = $this->tokens[$opener];
        $open->pair = $token;
        $this->tokens[$opener] = $open;
        $close = $this->tokens[$token];
        $close->pair = $opener;
        $this->tokens[$token] = $close;
    }

    /**
     * @param int $lastBetweenWords
     * @param int $token
     * @param int $at
     */
    private function closeBare(int $at, int $token, int $lastBetweenWords): void
    {
        $opener = $this->entries[$at]['token'];
        if ($lastBetweenWords < $opener) {
            $this->closeEntry($at, $token);

            return;
        }
        $this->unlink($at);
        $dead = $this->entries[$at];
        $dead['cls'] = PlanPairs::DEAD;
        $this->entries[$at] = $dead;
        if ($at === count($this->entries) - 1) {
            $this->pop();
        }
    }

    /**
     * @param int $token
     */
    private function bareDelimiter(int $token): void
    {
        $t = $this->tokens[$token];
        $slash = $t->mark === strpos(PlanPairs::MARKS, '/');
        $cls = $slash ? PlanPairs::BARE_CLASS : PlanPairs::BARE_CLASS + 1;
        $top = $this->top[$cls];
        if (($t->flags & PlanPairs::BETWEEN_WORDS) !== 0) {
            if ($slash) {
                $this->lastSlash = $token;
            } else {
                $this->lastStar = $token;
            }
        } elseif (($t->flags & PlanPairs::CAN_CLOSE) !== 0 && $top > $this->floor) {
            $this->closeBare($top, $token, $slash ? $this->lastSlash : $this->lastStar);
        } elseif (($t->flags & PlanPairs::CAN_OPEN) !== 0 && $this->live < PlanPairs::DEPTH_CAP) {
            $this->top[$cls] = $this->push($token, $cls, $top);
        }
    }

    /**
     * @param int $token
     */
    private function bracedCloser(int $token): void
    {
        $t = $this->tokens[$token];
        $top = $this->top[$t->mark];
        if ($top <= $this->floor) {
            if ($t->flags === 0) {
                return;
            }
            $t->kind = PlanPairs::DELIMITER;
            $t->end--;
            $this->tokens[$token] = $t;
            $this->bareDelimiter($token);

            return;
        }
        $entry = $this->entries[$top];
        $this->lastSlash = $entry['slash'];
        $this->lastStar = $entry['star'];
        if ($this->tokens[$entry['token']]->end !== $t->start) {
            $this->closeEntry($top, $token);

            return;
        }
        $this->unlink($top);
        $this->pop();
    }

    /**
     * @param int $token
     */
    private function enter(int $token): void
    {
        if ($this->live >= PlanPairs::DEPTH_CAP) {
            $this->demoted = true;

            return;
        }
        $this->floor = $this->push($token, PlanPairs::BARRIER, $this->floor);
        $this->lastSlash = -1;
        $this->lastStar = -1;
    }

    private function leave(): void
    {
        $at = $this->floor;
        if ($at < 0) {
            return;
        }
        $this->removeAbove($at);
        $entry = $this->entries[$at];
        $this->floor = $entry['below'];
        $this->lastSlash = $entry['slash'];
        $this->lastStar = $entry['star'];
        $this->live--;
        $this->pop();
    }

    /**
     * @param int $token
     */
    private function braceOpener(int $token): void
    {
        $mark = $this->tokens[$token]->mark;
        if ($this->live < PlanPairs::DEPTH_CAP) {
            $this->top[$mark] = $this->push($token, $mark, $this->top[$mark]);
        }
    }
}

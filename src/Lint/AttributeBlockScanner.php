<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The attribute-block pattern of `inline-attribute-as-text`, served by a brace scanner instead of PCRE backtracking,
 * which runs quadratic on a line of `{"}"` (carve-js `lint/linear-patterns.ts`). It answers what the pattern answers
 * with JS semantics: `$` is the end of the text only.
 *
 * @internal
 */
final class AttributeBlockScanner
{
    /**
     * @var string
     */
    public const SOURCE = '(?<block>\{(?:[^}"\'\\\\\n]++|"(?:[^"\\\\\n]++|\\\\[^\n])*"|\'(?:[^\'\\\\\n]++|\\\\[^\n])*\'|\\\\[^\n])*'
        . '(?:\}|"(?:[^"}\\\\\n]++|\\\\[^\n])*\}(?:[^"\\\\\n]++|\\\\[^\n])*\\\\?$'
        . '|\'(?:[^\'}\\\\\n]++|\\\\[^\n])*\}(?:[^\'\\\\\n]++|\\\\[^\n])*\\\\?$)'
        . '|\{(?:\\\\[^\n]|[^}\\\\\n]++)*\})';

    /**
     * End of the quoted alternative per opener, -1 where only the fallback can match.
     *
     * @var array<int, int>
     */
    private array $memo = [];

    private readonly int $length;

    private readonly int $lastLine;

    public function __construct(private readonly string $text)
    {
        $this->length = strlen($text);
        $last = strrpos($text, "\n");
        $this->lastLine = $last === false ? -1 : $last;
    }

    /**
     * Every match from the start of the text, in the shape of `preg_match_all` with `PREG_SET_ORDER |
     * PREG_OFFSET_CAPTURE`.
     *
     * @return array<int, array<int|string, array{0: string, 1: int}>>
     */
    public function matchAll(): array
    {
        $matches = [];
        $from = 0;
        while (($span = $this->next($from)) !== null) {
            [$start, $end] = $span;
            $part = [substr($this->text, $start, $end - $start), $start];
            $matches[] = [0 => $part, 'block' => $part, 1 => $part];
            $from = $end;
        }

        return $matches;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function next(int $from): ?array
    {
        for ($open = strpos($this->text, '{', $from); $open !== false; $open = strpos($this->text, '{', $open + 1)) {
            $fallback = $this->unquotedEnd($open);
            if ($fallback > 0) {
                $quoted = $this->quotedEnd($open);

                return [$open, $quoted < 0 ? $fallback : $quoted];
            }
            $nextLine = strpos($this->text, "\n", $open);
            if ($nextLine === false) {
                break;
            }
            $open = $nextLine;
        }

        return null;
    }

    private function unquotedEnd(int $open): int
    {
        $close = $this->lineFind($open, '}');

        return $close < 0 ? -1 : $close + 1;
    }

    private function lineFind(int $open, string $stop): int
    {
        $stops = "\n\\" . $stop;
        for ($at = $open + 1; $at < $this->length; $at += 2) {
            $at += strcspn($this->text, $stops, $at);
            $char = $this->text[$at] ?? "\n";
            if ($char === $stop) {
                return $at;
            }
            if ($char === "\n" || ($this->text[$at + 1] ?? '') === "\n") {
                break;
            }
        }

        return -1;
    }

    /**
     * The quoted alternative. Its element loop has no choice point, so a loop that passes an opener goes on as the
     * loop started at that opener would; the memo keeps a line of `{"}"` linear.
     */
    private function quotedEnd(int $open): int
    {
        if (isset($this->memo[$open])) {
            return $this->memo[$open];
        }
        $openers = [$open];
        $end = $this->scan($open, $openers);
        foreach ($openers as $opener) {
            $this->memo[$opener] = $end;
        }

        return $end;
    }

    /**
     * @param int $open
     * @param array<int> $openers
     */
    private function scan(int $open, array &$openers): int
    {
        for ($at = $open + 1; $at < $this->length;) {
            if ($this->text[$at] === '{') {
                if (isset($this->memo[$at])) {
                    return $this->memo[$at];
                }
                $openers[] = $at;
            }
            $next = $this->step($at);
            if ($next < 0) {
                return $this->stopAt($at);
            }
            $at = $next;
        }

        return -1;
    }

    private function step(int $at): int
    {
        $char = $this->text[$at];
        if ($char === '\\') {
            return ($this->text[$at + 1] ?? '') === "\n" ? -1 : $at + 2;
        }
        if ($char === '"' || $char === "'") {
            $close = $this->lineFind($at, $char);

            return $close < 0 ? -1 : $close + 1;
        }

        if ($char === "\n" || $char === '}') {
            return -1;
        }

        return $at + 1 + strcspn($this->text, "{}\"'\\\n", $at + 1);
    }

    private function stopAt(int $at): int
    {
        $char = $this->text[$at];
        if ($char === '}') {
            return $at + 1;
        }
        if ($char !== '"' && $char !== "'") {
            return -1;
        }

        // An unmatched quote reaches the end of the text through a `}`.
        return $at > $this->lastLine && $this->lineFind($at, '}') >= 0 ? $this->length : -1;
    }
}

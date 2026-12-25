<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The word an attribute group behind plain text applies to: the 0.1 word, which runs over the escapes and unpaired
 * delimiters djot.js splits text at (carve#2848).
 *
 * @internal
 */
final class DjotWordAttributes
{
    /**
     * @var string Where djot.js starts a new piece of text.
     */
    private const PIECE_STARTS = "\r\n\"'()*+.:<=[\\]^_`\${}~-";

    /**
     * @var array<int, int>|null The `{` each unescaped `}` closes.
     */
    private ?array $openers = null;

    /**
     * @param string $text The text before the group, up to the last node.
     * @param array<int, true> $escapes The offsets of its escaped characters.
     * @param bool $inLink Link text keeps an unescaped `]` inside the word.
     */
    public function __construct(
        private readonly string $text,
        private readonly array $escapes,
        private readonly bool $inLink,
    ) {
    }

    /**
     * The offset of the word, null when white space ends the text and the group attaches to nothing.
     */
    public function start(): ?int
    {
        $length = strlen($this->text);
        $from = $this->afterSpace();
        if ($from === $length) {
            return null;
        }
        $last = $length - 1;
        $own = !isset($this->escapes[$last]) && str_contains('`*_~^]>', $this->text[$last])
            ? $length : $this->begin($length, $from);
        if ($own < $length) {
            return $own;
        }
        $piece = max($from, $this->pieceStart($last));

        return min($this->begin($piece, $from), $piece);
    }

    private function afterSpace(): int
    {
        $from = strlen($this->text) - strcspn(strrev($this->text), " \t\n\r\f\v");
        $tail = substr($this->text, $from);
        if (preg_match('/[\x80-\xFF]/', $tail) === 1 && preg_match('/.*[' . DjotHtmlRenderer::JS_SPACE . ']/su', $tail, $match) === 1) {
            return $from + strlen($match[0]);
        }

        return $from;
    }

    private function pieceStart(int $last): int
    {
        for ($at = $last; $at >= 0; $at--) {
            if (isset($this->escapes[$at]) || str_contains(self::PIECE_STARTS, $this->text[$at])) {
                return $at === $last ? $at : $at + 1;
            }
        }

        return 0;
    }

    /**
     * A word right after an unescaped `{` does not take a leading `+`, `-` or `=`, which opens an edit mark.
     */
    private function begin(int $end, int $from): int
    {
        $begin = $this->walk($end, $from);

        return $begin > 0 && $this->text[$begin - 1] === '{' && !isset($this->escapes[$begin - 1])
            && str_contains('+-=', $this->text[$begin] ?? ' ') ? $begin + 1 : $begin;
    }

    private function walk(int $end, int $from): int
    {
        $at = $end;
        while ($at > $from) {
            $index = $at - 1;
            if (isset($this->escapes[$index])) {
                $at--;

                continue;
            }
            $char = $this->text[$index];
            if ($char === '}') {
                $before = $this->beforeCloser($index);
                if ($before === null) {
                    break;
                }
                $at = $before;

                continue;
            }
            if ($this->endsWord($char, $index)) {
                break;
            }
            $at--;
        }

        return $at;
    }

    private function endsWord(string $char, int $index): bool
    {
        return match ($char) {
            ']' => !$this->inLink,
            '{' => !$this->isLiteralBrace($index),
            default => str_contains("\"'[`>|", $char),
        };
    }

    /**
     * Where the word goes on before an unescaped `}`, or null when the `}` ends it.
     */
    private function beforeCloser(int $close): ?int
    {
        $this->openers ??= $this->braceOpeners();
        $open = $this->openers[$close] ?? null;
        if ($open !== null && (isset($this->escapes[$open]) || $this->isLiteralBrace($open))) {
            $pair = substr($this->text, $open, $close - $open);

            return preg_match('/[' . DjotHtmlRenderer::JS_SPACE . ']/u', $pair) === 1 ? $close : $open;
        }

        return $close > 0 && str_contains('+-=~^*_', $this->text[$close - 1]) ? $close - 1 : null;
    }

    /**
     * @return array<int, int>
     */
    private function braceOpeners(): array
    {
        $openers = [];
        $stack = [];
        for ($at = strcspn($this->text, '{}'); $at < strlen($this->text); $at += 1 + strcspn($this->text, '{}', $at + 1)) {
            if ($this->text[$at] === '{') {
                $stack[] = $at;
            } elseif (!isset($this->escapes[$at]) && $stack !== []) {
                $openers[$at] = array_pop($stack);
            }
        }

        return $openers;
    }

    private function isLiteralBrace(int $open): bool
    {
        return preg_match('/\A[.#% \tA-Za-z]/', $this->text[$open + 1] ?? '') === 1;
    }
}

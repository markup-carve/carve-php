<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * The image openers that form no image, read off a scan that is right up to one offset (C2-I-074).
 *
 * An open image reads every `%%` up to its closing bracket as text, so what stands before it changes that bracket only
 * through a note that is open there (C2-I-089).
 *
 * @internal
 */
final class UnformedOpeners
{
    /**
     * The first `^[` that may open a note which holds what follows.
     */
    private readonly int $firstNote;

    /**
     * The next caret bracket, `^[` or `[^`, from the offset asked for last.
     */
    private int $nextCaret = -1;

    /**
     * @param string $text
     * @param \MarkupCarve\Carve\Inline\Scanner $scanner
     * @param int $rightEnd The offset up to which the scan is right.
     */
    public function __construct(
        private readonly string $text,
        private readonly Scanner $scanner,
        private readonly int $rightEnd,
    ) {
        $this->firstNote = $this->firstNote();
    }

    /**
     * @param array<int, int> $formed The closing bracket of each image that formed, by its `!`.
     *
     * @return array<int, true>
     */
    public function offsets(array $formed): array
    {
        $offsets = [];
        foreach ($this->scanner->imageOpeners as $opener) {
            if (!isset($formed[$opener]) && ($opener < $this->rightEnd || $this->standsAlone($opener))) {
                $offsets[$opener] = true;
            }
        }

        return $offsets;
    }

    /**
     * Whether the opener reads the same whatever stands before it. The depth cap counts what is open there and may
     * refuse a bracket inside (C2-I-118), so near it only an opener that closes with none inside does.
     */
    private function standsAlone(int $opener): bool
    {
        $close = $this->scanner->openerCloses[$opener] ?? null;
        if ($this->scanner->capTracking) {
            return $close !== null && strcspn($this->text, '[', $opener + 2, $close - $opener - 2) === $close - $opener - 2;
        }

        return $opener < $this->firstNote || $this->nextCaret($opener + 2) >= ($close ?? $this->scanner->n);
    }

    private function firstNote(): int
    {
        $at = 0;
        while (($at = strpos($this->text, '^[', $at)) !== false) {
            $close = $this->scanner->noteStates[$at] ?? -1;
            if ($close < 0 || $close >= $this->rightEnd) {
                return $at;
            }
            $at = $close;
        }

        return $this->scanner->n;
    }

    private function nextCaret(int $from): int
    {
        if ($this->nextCaret < $from) {
            $this->nextCaret = $from + strcspn($this->text, '^', $from);
            while ($this->nextCaret < $this->scanner->n && !$this->isCaretBracket($this->nextCaret, $from)) {
                $this->nextCaret += 1 + strcspn($this->text, '^', $this->nextCaret + 1);
            }
        }

        return $this->nextCaret;
    }

    private function isCaretBracket(int $caret, int $from): bool
    {
        return ($this->text[$caret + 1] ?? '') === '[' || ($caret > $from && $this->text[$caret - 1] === '[');
    }
}

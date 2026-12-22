<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * The scan of text-note openers across the inline children of one node (carve-js `TextNoteScan`): the bracket depth
 * of the open note, its `]` at depth one, and whether the last text ended in a caret.
 *
 * @internal
 */
final class TextNoteScan
{
    public int $depth = 0;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $closers = [];

    public bool $caret = false;

    public function reset(): void
    {
        $this->depth = 0;
        $this->closers = [];
        $this->caret = false;
    }

    /**
     * Reads the text `text`; under Stage B a caret at the end of the text before opens a note with this text's `[`,
     * and a later `^[` restarts a note whose closers are known.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param bool $stageB
     * @param list<int> $escaped The offsets that take a backslash, which open nothing. Beside one, each `^[` starts a
     *   note of its own.
     */
    public function scan(Node $text, bool $stageB, array $escaped = []): void
    {
        $value = $text->value ?? '';
        $masked = false;
        foreach ($escaped as $offset) {
            if ($value[$offset] === Atom::OPEN || $value[$offset] === Atom::CARET) {
                $value[$offset] = Atom::ESCAPE;
                $masked = true;
            }
        }
        $at = 0;
        if ($stageB && $this->caret && ($value[0] ?? '') === Atom::OPEN) {
            $this->depth = 1;
            $this->closers = [];
            $at = 1;
        }
        $this->caret = $stageB && str_ends_with($value, Atom::CARET);
        for ($n = strlen($value); $at < $n; $at++) {
            if (($masked || $this->depth === 0 || ($stageB && $this->closers !== [])) && substr($value, $at, 2) === Atom::NOTE) {
                $this->depth = 1;
                if (!$stageB) {
                    $this->closers = [];
                }
                $at++;
            } elseif ($this->depth > 0 && $value[$at] === Atom::OPEN) {
                $this->depth++;
            } elseif ($this->depth === 1 && $value[$at] === Atom::CLOSE) {
                $this->closers[] = new Escape($text, $at);
            } elseif ($this->depth > 1 && $value[$at] === Atom::CLOSE) {
                $this->depth--;
            }
        }
    }
}

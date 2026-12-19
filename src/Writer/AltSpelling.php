<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\Markers;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Scanner;

/**
 * C2-W-097: one spelling of an image's alternative text, with the positions it escapes.
 *
 * @internal
 */
final class AltSpelling
{
    /**
     * Positions inside raw content (code spans, comments, autolinks).
     *
     * @var array<int, true>
     */
    private array $raw = [];

    /**
     * Positions that get a backslash.
     *
     * @var array<int, true>
     */
    private array $lone = [];

    private function __construct(private readonly string $alt)
    {
    }

    public static function spell(string $alt, bool $bare = false, bool $swap = true, bool $every = false): string
    {
        $spelling = new self($alt);
        $spelling->rawAtoms();
        if ($every) {
            $spelling->everyBracket();
        } elseif (!$bare) {
            $spelling->unpartnered($swap);
        }
        $spelling->listMarkers();

        return $spelling->escaped();
    }

    private function escaped(): string
    {
        $out = '';
        $length = strlen($this->alt);
        for ($at = 0; $at < $length; $at++) {
            $char = $this->alt[$at];
            if ($char === Atom::ESCAPE && ($at + 1 === $length || Text::isPunct($this->alt[$at + 1]))) {
                $out .= '\\';
            } elseif (isset($this->lone[$at])) {
                $out .= '\\';
            }
            $out .= $char;
        }

        return $out;
    }

    /**
     * C2-W-097: a continued alt line must not become a list item in its enclosing block.
     */
    private function listMarkers(): void
    {
        $start = strpos($this->alt, "\n");
        $length = strlen($this->alt);
        while ($start !== false && ++$start < $length) {
            $end = strpos($this->alt, "\n", $start);
            $lineEnd = $end === false ? $length : $end;
            $line = substr($this->alt, $start, $lineEnd - $start) . ($end === false ? Atom::CLOSE : '');
            if (LineShapes::div($line, 0, strlen($line)) !== null || str_starts_with($line, Shape::COMMENT_FENCE)) {
                $this->lone[$start] = true;
            }
            if ($start < $lineEnd && !Markers::quickReject($this->alt, $start, $lineEnd)) {
                $marker = Markers::read($this->alt, $start, $lineEnd);
                if ($marker !== null) {
                    $this->lone[$marker->ordered ? $marker->end - 1 : $start] = true;
                }
            }
            $start = $end;
        }
    }

    private function rawAtoms(): void
    {
        $length = strlen($this->alt);
        for ($at = 0; $at < $length; $at++) {
            $end = $this->atomEnd($at);
            if ($end > 0) {
                for ($part = $at; $part < $end; $part++) {
                    $this->raw[$part] = true;
                }
                $at = $end - 1;
            } elseif ($end < 0) {
                $this->lone[$at] = true;
                while ($this->alt[$at] === Atom::TICK && ($this->alt[$at + 1] ?? '') === Atom::TICK) {
                    $this->lone[++$at] = true;
                }
            }
        }
    }

    /**
     * The end of the code span, braced comment, autolink or cross-reference that opens at `$at` of the alt, -1 if a code
     * span or comment has no closer, 0 if none opens (C2-I-005).
     *
     * @param int $at
     *
     * @return int
     */
    private function atomEnd(int $at): int
    {
        $char = $this->alt[$at];
        $next = $this->alt[$at + 1] ?? '';
        if ($char === Atom::ANGLE) {
            return $this->angleAtomEnd($at);
        }
        if ($char === Marks::LBRACE && $next !== '' && str_contains(Marks::COMMENTS, $next)) {
            $close = strpos($this->alt, $next . Marks::RBRACE, $at + 2);

            return $close === false ? -1 : $close + 2;
        }
        // A negative offset reads from the end of the string, so the first character has no run before it.
        if ($char !== Atom::TICK || ($at > 0 && $this->alt[$at - 1] === Atom::TICK)) {
            return 0;
        }
        $size = strspn($this->alt, Atom::TICK, $at);
        $search = $at + $size;
        while (($found = strpos($this->alt, Atom::TICK, $search)) !== false) {
            $run = strspn($this->alt, Atom::TICK, $found);
            if ($run === $size) {
                return $found + $size;
            }
            $search = $found + $run;
        }

        return -1;
    }

    /**
     * C2-I-073, C2-I-096: the end of the autolink or cross-reference at `$at` of the alt, or 0.
     *
     * @param int $at
     *
     * @return int
     */
    private function angleAtomEnd(int $at): int
    {
        if (substr($this->alt, $at, strlen(Atom::XREF)) === Atom::XREF) {
            $close = $at + 3 + strcspn($this->alt, "> \n", $at + 3);

            return ($this->alt[$close] ?? '') === Atom::ANGLE_END && $close > $at + 3 ? $close + 1 : 0;
        }
        $close = strpos($this->alt, Atom::ANGLE_END, $at + 1);
        if ($close === false) {
            return 0;
        }
        $body = substr($this->alt, $at + 1, $close - $at - 1);

        return Scanner::isUrl($body) || Scanner::isEmail($body) ? $close + 1 : 0;
    }

    /**
     * Every bracket of the alt outside raw content, which then pairs with nothing.
     */
    private function everyBracket(): void
    {
        $length = strlen($this->alt);
        for ($at = 0; $at < $length; $at++) {
            if (!isset($this->raw[$at]) && ($this->alt[$at] === Atom::OPEN || $this->alt[$at] === Atom::CLOSE)) {
                $this->lone[$at] = true;
            }
        }
    }

    /**
     * The brackets of the alt outside raw content that have no partner in it. Unescaped, a `[^` and its partner read as
     * a footnote label and end the image text early, so a `]` right behind `[^` counts as one, and with `$swap` a lone
     * `]` after such a pair takes over its `[`. A link tail glued to a closed pair is an atom.
     *
     * @param bool $swap
     */
    private function unpartnered(bool $swap): void
    {
        $open = [];
        $notes = [];
        $length = strlen($this->alt);
        for ($at = 0; $at < $length; $at++) {
            if (isset($this->raw[$at])) {
                continue;
            }
            if ($this->alt[$at] === Atom::OPEN) {
                $open[] = $at;
            } elseif ($this->alt[$at] === Atom::CLOSE) {
                if ($at >= 2 && $this->alt[$at - 1] === Atom::CARET && end($open) === $at - 2) {
                    $this->lone[$at] = true;
                } elseif ($open !== []) {
                    $opener = array_pop($open);
                    if (($this->alt[$opener + 1] ?? '') === Atom::CARET) {
                        $notes[] = $at;
                    } elseif (($this->alt[$at + 1] ?? '') === Atom::TAIL && !isset($this->raw[$at + 1])) {
                        $end = AltSource::tailEnd($this->alt, $at + 1);
                        $at = $end < 0 ? $at : $end - 1;
                    }
                } else {
                    $this->lone[$swap && $notes !== [] ? array_pop($notes) : $at] = true;
                }
            }
        }
        foreach ($open as $at) {
            $this->lone[$at] = true;
        }
    }
}

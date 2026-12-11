<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

/**
 * UTF-8 boundaries of a byte string: an edit never splits a valid character or one ill-formed unit that a decoder
 * replaces as a whole.
 *
 * @internal
 */
final class Utf8Units
{
    /**
     * @return string One byte per offset `0..strlen($bytes)`: `"\1"` where an edit may start or end.
     */
    public function boundaries(string $bytes): string
    {
        $length = strlen($bytes);
        $allowed = str_repeat("\0", $length + 1);
        $allowed[0] = "\1";
        for ($at = 0; $at < $length;) {
            $at += $this->unitWidth($bytes, $at, $length);
            $allowed[$at] = "\1";
        }

        return $allowed;
    }

    public function allowed(string $boundaries, int $at): bool
    {
        return $at >= 0 && $at < strlen($boundaries) && $boundaries[$at] === "\1";
    }

    /**
     * The edit that turns `$before` into `$after`, without their common head and tail, at UTF-8 boundaries of both.
     */
    public function narrow(string $before, string $after, int $startOffset): ?SourceEdit
    {
        $lengthBefore = strlen($before);
        $lengthAfter = strlen($after);
        $head = $this->commonHead($before, $after);
        $tail = 0;
        while (
            $tail < $lengthBefore - $head && $tail < $lengthAfter - $head
            && $before[$lengthBefore - $tail - 1] === $after[$lengthAfter - $tail - 1]
        ) {
            $tail++;
        }
        if ($head === $lengthBefore && $head === $lengthAfter) {
            return null;
        }
        $left = $this->boundaries($before);
        $right = $this->boundaries($after);
        while ($head > 0 && ($left[$head] !== "\1" || $right[$head] !== "\1")) {
            $head--;
        }
        while ($tail > 0 && ($left[$lengthBefore - $tail] !== "\1" || $right[$lengthAfter - $tail] !== "\1")) {
            $tail--;
        }

        return new SourceEdit(
            $startOffset + $head,
            $startOffset + $lengthBefore - $tail,
            substr($after, $head, $lengthAfter - $tail - $head),
        );
    }

    private function commonHead(string $before, string $after): int
    {
        $limit = min(strlen($before), strlen($after));
        $head = strspn($before ^ $after, "\0");

        return min($head, $limit);
    }

    private function sequenceWidth(int $first): int
    {
        return match (true) {
            $first < 0x80 => 1,
            $first >= 0xC2 && $first <= 0xDF => 2,
            $first >= 0xE0 && $first <= 0xEF => 3,
            $first >= 0xF0 && $first <= 0xF4 => 4,
            default => 1,
        };
    }

    private function validSecond(int $first, int $second): bool
    {
        if ($second < 0x80 || $second > 0xBF) {
            return false;
        }

        return match ($first) {
            0xE0 => $second >= 0xA0,
            0xED => $second <= 0x9F,
            0xF0 => $second >= 0x90,
            0xF4 => $second <= 0x8F,
            default => true,
        };
    }

    private function unitWidth(string $bytes, int $at, int $length): int
    {
        $first = ord($bytes[$at]);
        $width = $this->sequenceWidth($first);
        if ($width === 1 || $at + 1 >= $length || !$this->validSecond($first, ord($bytes[$at + 1]))) {
            return 1;
        }
        $consumed = 2;
        while ($consumed < $width && $at + $consumed < $length && (ord($bytes[$at + $consumed]) & 0xC0) === 0x80) {
            $consumed++;
        }

        return $consumed;
    }
}

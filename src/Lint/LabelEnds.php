<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * C2-I-076, C2-I-077: where a label of a content ends. The positions asked for only grow, so each end is found once.
 *
 * @internal
 */
final class LabelEnds
{
    private int $bracket = 0;

    private int $comment = 0;

    private readonly int $length;

    public function __construct(private readonly string $source)
    {
        $this->length = strlen($source);
    }

    /**
     * The first `]` from a byte on that no backslash escapes, or null.
     */
    public static function nextClose(string $text, int $from): ?int
    {
        $at = strpos($text, ']', $from);
        while ($at !== false && Support::escaped($text, $at)) {
            $at = strpos($text, ']', $at + 1);
        }

        return $at === false ? null : $at;
    }

    /**
     * The `]` that closes a label opened at a byte, or null where a line comment or the end of the content comes first.
     */
    public function close(int $at): ?int
    {
        if ($this->bracket <= $at) {
            $this->bracket = self::nextClose($this->source, $at) ?? $this->length;
        }
        if ($this->comment <= $at) {
            $this->comment = $this->nextComment($at);
        }

        return $this->bracket < $this->comment ? $this->bracket : null;
    }

    /**
     * C2-I-087: `[^]` has no label, so its `[` is text.
     */
    public function isEmptyFootnote(int $at): bool
    {
        $close = $this->close($at);

        return $close !== null && $at + 2 + strspn($this->source, " \t\r\n", $at + 2) >= $close;
    }

    /**
     * The last `]` or line comment mark between two bytes, or the byte before the first: only a label opened behind it
     * runs on to the end.
     */
    public function last(int $from, int $to): int
    {
        $text = substr($this->source, $from, $to - $from);

        return $from + max($this->lastClose($text), $this->lastComment($text));
    }

    private function nextComment(int $from): int
    {
        return preg_match('/(?:[ \t\n]|\xC2\xA0)%%/', $this->source, $match, PREG_OFFSET_CAPTURE, $from) === 1
            ? $match[0][1] : $this->length;
    }

    /**
     * The last `]` that no backslash escapes, or -1.
     */
    public function lastClose(string $text): int
    {
        $at = strrpos($text, ']');
        while ($at !== false && Support::escaped($text, $at)) {
            $at = strrpos($text, ']', $at - 1 - strlen($text));
        }

        return $at === false ? -1 : $at;
    }

    private function lastComment(string $text): int
    {
        $at = strrpos($text, '%%');
        while ($at !== false && $at > 0 && !$this->spaceBefore($text, $at)) {
            $at = strrpos($text, '%%', $at - 1 - strlen($text));
        }

        return $at === false || $at === 0 ? -1 : $at;
    }

    private function spaceBefore(string $text, int $at): bool
    {
        $before = $text[$at - 1];

        return str_contains(" \t\n", $before) || ($before === "\xA0" && ($text[$at - 2] ?? '') === "\xC2");
    }
}

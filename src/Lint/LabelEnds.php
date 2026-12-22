<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * C2-I-076, C2-I-077: where a label of a line ends. The positions asked for only grow, so each end is found once.
 *
 * @internal
 */
final class LabelEnds
{
    private int $bracket = 0;

    private int $comment = 0;

    private readonly int $length;

    /**
     * The last `]` or line comment mark of the line, or -1.
     */
    private ?int $last = null;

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
     * The `]` that closes a label opened at a byte, or null where a line comment or the end of the line comes first.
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

        return $close !== null && $at + 2 + strspn($this->source, " \t", $at + 2) >= $close;
    }

    /**
     * Whether neither a `]` nor a line comment ends a label opened at a byte.
     */
    public function runsOut(int $at): bool
    {
        $this->last ??= max($this->lastClose(), $this->lastComment());

        return $this->last < $at;
    }

    private function nextComment(int $from): int
    {
        return preg_match('/(?:[ \t]|\xC2\xA0)%%/', $this->source, $match, PREG_OFFSET_CAPTURE, $from) === 1
            ? $match[0][1] : $this->length;
    }

    private function lastClose(): int
    {
        $at = strrpos($this->source, ']');
        while ($at !== false && Support::escaped($this->source, $at)) {
            $at = strrpos($this->source, ']', $at - 1 - $this->length);
        }

        return $at === false ? -1 : $at;
    }

    private function lastComment(): int
    {
        $at = strrpos($this->source, '%%');
        while ($at !== false && $at > 0 && !$this->spaceBefore($at)) {
            $at = strrpos($this->source, '%%', $at - 1 - $this->length);
        }

        return $at === false || $at === 0 ? -1 : $at;
    }

    private function spaceBefore(int $at): bool
    {
        $before = $this->source[$at - 1];

        return $before === ' ' || $before === "\t" || ($before === "\xA0" && ($this->source[$at - 2] ?? '') === "\xC2");
    }
}

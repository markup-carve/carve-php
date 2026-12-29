<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-W-016, C2-W-117: a blank line ends the block, so a code span is written without one.
 *
 * @internal
 */
final readonly class CodeValue
{
    public function __construct(private string $value)
    {
    }

    /**
     * The value with a space in place of each line feed of its blank lines. The first line stands behind the opening run
     * and the last one before the closing run, so neither is blank.
     */
    public function joined(): string
    {
        if (!str_contains($this->value, "\n") || preg_match('/\n[ \t]*\r?\n/', $this->value) !== 1) {
            return $this->value;
        }
        $lines = explode("\n", $this->value);
        $last = count($lines) - 1;
        $joined = $lines[0];
        $behindBlank = false;
        for ($at = 1; $at <= $last; $at++) {
            $isBlank = $at < $last && preg_match('/^[ \t]*\r?$/D', $lines[$at]) === 1;
            $joined .= ($behindBlank || $isBlank ? ' ' : "\n") . $lines[$at];
            $behindBlank = $isBlank;
        }

        return $joined;
    }
}

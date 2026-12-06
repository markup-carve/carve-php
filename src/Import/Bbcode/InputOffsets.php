<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * Byte offsets in the line-feed-normalized input mapped back to the caller's input, where each CRLF was two bytes.
 *
 * @internal
 */
final class InputOffsets
{
    /**
     * The normalized offset of each line feed that was a CRLF, ascending.
     *
     * @var array<int, int>
     */
    private array $folded = [];

    public function __construct(string $normalized, string $original)
    {
        if ($normalized === $original) {
            return;
        }
        preg_match_all('/\r\n/', $original, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as $k => $match) {
            $this->folded[] = $match[1] - $k;
        }
    }

    public function original(int $offset): int
    {
        $low = 0;
        $high = count($this->folded);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($this->folded[$mid] < $offset) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $offset + $low;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * The state of a scan where another one goes on from it, most often at the end of a part (C2-I-074): no note is open there
 * that may close, and no open image may cover a `%%` in front. The tokens in front are not kept, since a last read of the
 * whole content builds them.
 *
 * @phpstan-type Frame array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>}
 *
 * @internal
 */
final class ScanMark
{
    /**
     * The open brackets as a scan starts with them, each with the number of its token, and these tokens. Many scans go on
     * from one mark.
     *
     * @var array{array<int, Frame>, array<int, array{int, string, int, int, bool}>}|null
     */
    private ?array $opened = null;

    /**
     * @param int $at
     * @param array<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>}> $frames
     * @param array<array{0: string, 1: int, 2: int, 3: int}> $capDelims
     * @param array<string, int> $capPoison
     * @param array<string, true> $bareSeen
     * @param array<int, int> $commentStart The run of braced comments that ends at the mark.
     * @param int $textStart
     * @param int $openImages
     * @param int $lastKept The last `%%` read as text, or -1.
     * @param array<array{0: int, 1: int}> $textNoteFloors
     * @param int $textNotes How many notes that are text count as open entries.
     * @param int $openNotes
     */
    public function __construct(
        public readonly int $at = 0,
        public readonly array $frames = [],
        public readonly array $capDelims = [],
        public readonly array $capPoison = ['*' => 0, '/' => 0],
        public readonly array $bareSeen = [],
        public readonly array $commentStart = [],
        public readonly int $textStart = 0,
        public readonly int $openImages = 0,
        public readonly int $lastKept = -1,
        public readonly array $textNoteFloors = [],
        public readonly int $textNotes = 0,
        public readonly int $openNotes = 0,
    ) {
    }

    /**
     * The open brackets for a scan that starts at the mark, and a token of text for each. It stands for the opener and all
     * behind it up to the mark.
     *
     * @return array{array<int, Frame>, array<int, array{int, string, int, int, bool}>}
     */
    public function opened(): array
    {
        if ($this->opened === null) {
            $frames = array_values($this->frames);
            $tokens = [];
            foreach ($frames as $number => $frame) {
                if ($frame[1] !== $number) {
                    $frames[$number][1] = $number;
                }
                $tokens[] = [Scanner::TEXT, '', $frame[2], $frame[3], false];
            }
            $this->opened = [$frames, $tokens];
        }

        return $this->opened;
    }
}

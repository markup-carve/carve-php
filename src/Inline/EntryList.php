<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * Reads the open entries of a scan at its line starts. The lower ones most often stay from one to the next, so they are
 * shared.
 *
 * @internal
 */
final class EntryList
{
    /**
     * @var array<\MarkupCarve\Carve\Inline\OpenEntry> The entries of the last line start.
     */
    private array $entries = [];

    private int $count = 0;

    private ?OpenEntry $top = null;

    /**
     * How many delimiters stand above the last floor, how many marks of the two kinds stood in front of the last one, and
     * the places of these marks.
     */
    private int $segment = 0;

    /**
     * @var array{int, int}
     */
    private array $marks = [0, 0];

    /**
     * @var array{int, int}
     */
    private array $places = [0, 0];

    private int $delimiters = 0;

    private int $belowImages = PHP_INT_MAX;

    /**
     * The frames, the delimiters and the floors that the entries were read from. Most of them stay the same from one line
     * start to the next.
     *
     * @var array<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>}>
     */
    private array $frames = [];

    /**
     * @var array<array{0: string, 1: int, 2: int, 3: int}>
     */
    private array $source = [];

    /**
     * @var array<array{0: int, 1: int}>
     */
    private array $floors = [];

    /**
     * How the list stood behind each frame: the number of entries, the last one, the delimiters and the floors read, and the
     * frames below the first image.
     *
     * @var array<array{int, \MarkupCarve\Carve\Inline\OpenEntry|null, int, int, int}>
     */
    private array $behind = [];

    /**
     * @param int $imageKind The kind of the frame of an image opener.
     */
    public function __construct(private readonly int $imageKind)
    {
    }

    /**
     * @param array<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>}> $frames
     * @param array<array{0: string, 1: int, 2: int, 3: int}> $delimiters
     * @param array<string, int> $marks
     * @param array<array{0: int, 1: int}> $floors The frames and the delimiters below each note that is text.
     */
    public function read(array $frames, array $delimiters, array $marks, array $floors): OpenStack
    {
        if ($frames !== $this->frames || $delimiters !== $this->source || $floors !== $this->floors) {
            $this->readEntries($frames, $delimiters, $floors);
            $this->frames = $frames;
            $this->source = $delimiters;
            $this->floors = $floors;
        }
        $places = $this->places;
        $code = $this->places($marks['*'], $marks['/']);
        $this->places = $places;

        return new OpenStack($this->top, $code, $this->belowImages);
    }

    /**
     * @param array<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>}> $frames
     * @param array<array{0: string, 1: int, 2: int, 3: int}> $delimiters
     * @param array<array{0: int, 1: int}> $floors
     */
    private function readEntries(array $frames, array $delimiters, array $floors): void
    {
        $same = $this->sameFrames($frames, $delimiters, $floors);
        [$this->count, $this->top, $this->delimiters, $floor, $this->belowImages] = $this->behind[$same - 1]
            ?? [0, null, 0, 0, PHP_INT_MAX];
        $this->segment = 0;
        for ($number = $same, $count = count($frames); $number < $count; $number++) {
            for (; isset($floors[$floor]) && $floors[$floor][0] <= $number; $floor++) {
                $this->addTextNote($delimiters, $floors[$floor][1]);
            }
            $this->addFrame($number, $frames[$number], $delimiters);
            $this->behind[$number] = [$this->count, $this->top, $this->delimiters, $floor, $this->belowImages];
        }
        for (; isset($floors[$floor]); $floor++) {
            $this->addTextNote($delimiters, $floors[$floor][1]);
        }
        $this->addDelimiters($delimiters, count($delimiters));
    }

    /**
     * How many frames are those of the last read, with the same floors and delimiters among them.
     *
     * @param array<array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>}> $frames
     * @param array<array{0: string, 1: int, 2: int, 3: int}> $delimiters
     * @param array<array{0: int, 1: int}> $floors
     */
    private function sameFrames(array $frames, array $delimiters, array $floors): int
    {
        $most = min(count($frames), count($this->frames));
        for ($same = 0; $same < $most && $frames[$same] === $this->frames[$same];) {
            $same++;
        }
        for ($floor = 0; ($floors[$floor] ?? null) === ($this->floors[$floor] ?? null) && isset($floors[$floor]);) {
            $floor++;
        }
        // The first floor that differs stands behind that many frames.
        $first = min($floors[$floor][0] ?? PHP_INT_MAX, $this->floors[$floor][0] ?? PHP_INT_MAX);
        $same = min($same, $first);
        if ($delimiters !== $this->source) {
            for ($last = 0; isset($delimiters[$last]) && $delimiters[$last] === ($this->source[$last] ?? null);) {
                $last++;
            }
            while ($same > 0 && $this->behind[$same - 1][2] > $last) {
                $same--;
            }
        }

        return $same;
    }

    /**
     * @param int $number
     * @param array{0: int, 1: int, 2: int, 3: int, 4: string, 5: array<array{string, int, int, int}>, 6: array<string, int>} $frame
     * @param array<array{0: string, 1: int, 2: int, 3: int}> $delimiters
     */
    private function addFrame(int $number, array $frame, array $delimiters): void
    {
        $this->addDelimiters($delimiters, count($frame[5]));
        if ($frame[0] === $this->imageKind) {
            $this->belowImages = min($this->belowImages, $number);
        }
        $this->add(EntryRole::Bracket, $frame[0] . $this->places($frame[6]['*'], $frame[6]['/']), $frame[2]);
        $this->segment = 0;
    }

    /**
     * @param array<array{0: string, 1: int, 2: int, 3: int}> $delimiters
     * @param int $below
     */
    private function addTextNote(array $delimiters, int $below): void
    {
        $this->addDelimiters($delimiters, $below);
        $this->add(EntryRole::TextNote, '');
        $this->segment = 0;
    }

    /**
     * Adds the delimiters up to a number of them.
     *
     * @param array<array{0: string, 1: int, 2: int, 3: int}> $delimiters
     * @param int $to
     */
    private function addDelimiters(array $delimiters, int $to): void
    {
        for (; $this->delimiters < $to; $this->delimiters++) {
            $delimiter = $delimiters[$this->delimiters];
            $this->add(EntryRole::Delimiter, $delimiter[0] . $this->places($delimiter[1], $delimiter[2]));
            $this->segment++;
            $this->marks = [$delimiter[1], $delimiter[2]];
        }
    }

    private function add(EntryRole $role, string $code, int $start = -1): void
    {
        $known = $this->entries[$this->count] ?? null;
        $entry = new OpenEntry($this->top, $role, $code, $start);
        if ($known === null || $known->below !== $this->top || !$known->isAlike($entry)) {
            $this->entries[$this->count] = $known = $entry;
        }
        $this->top = $known;
        $this->count++;
    }

    /**
     * How many of the delimiters above the last floor stood in front of the last of that many stars and slashes. The
     * numbers never fall from one delimiter to the next, so the last one tells.
     */
    private function places(int $stars, int $slashes): string
    {
        if ($this->segment === 0) {
            $this->places = [0, 0];

            return '';
        }
        $this->places = [
            $this->marks[0] < $stars ? $this->segment : $this->places[0],
            $this->marks[1] < $slashes ? $this->segment : $this->places[1],
        ];

        return ' ' . $this->places[0] . ' ' . $this->places[1];
    }
}

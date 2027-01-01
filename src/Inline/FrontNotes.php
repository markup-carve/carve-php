<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * The notes that are text in front of a note whose closing bracket moves further out (`NoteWalk`).
 *
 * @internal
 */
final class FrontNotes
{
    /**
     * The most of them that the walk checks at each step.
     *
     * @var int
     */
    private const MOST = 16;

    /**
     * The carets of those that never closed.
     *
     * @var array<int>
     */
    public readonly array $unclosed;

    /**
     * @var array<int>
     */
    private readonly array $starts;

    /**
     * The readings that tell of them, each with the brackets that are open in it when the note closes, those of them above
     * the note in front, and the room for more.
     *
     * @var array<int, array{\MarkupCarve\Carve\Inline\BracketReading, int, int, int}>
     */
    private array $readings = [];

    /**
     * Whether the record tells of each.
     */
    public readonly bool $areKnown;

    /**
     * The notes of a part that starts at an offset.
     */
    public function __construct(TextNotes $texts, NoteRecord $record, int $from, int $note)
    {
        $starts = array_filter($texts->starts(), static fn (int $start): bool => $start >= $from && $start < $note);
        sort($starts);
        $this->starts = $starts;
        $this->unclosed = array_values(array_filter($starts, $texts->neverClosed(...)));
        $this->areKnown = count($starts) <= self::MOST && $this->keepReadings($record, $note);
    }

    private function keepReadings(NoteRecord $record, int $note): bool
    {
        foreach ($this->starts as $start) {
            $reading = $record->reading($start);
            if ($reading === null) {
                return false;
            }
            $outside = $reading->depthAt($start + 2);
            $depth = $reading->depthAt($note) + 1;
            // The last note has the fewest brackets above it.
            $this->readings[spl_object_id($reading)] = [$reading, $depth, $depth - $outside, $reading->room - $outside];
        }

        return true;
    }

    /**
     * Whether they stay open where the closing bracket of the note stands at an offset now.
     */
    public function stayOpen(int $close): bool
    {
        foreach ($this->readings as [$reading, $depth, $above, $room]) {
            $teller = $reading->tellerAt($close);
            if ($teller === null) {
                return false;
            }
            if ((!$reading->isPlain() || $depth < $reading->depthAt($close)) && !$teller->fallsWithin($close, $above, $room)) {
                return false;
            }
        }

        return true;
    }
}

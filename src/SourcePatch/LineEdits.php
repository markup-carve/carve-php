<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

/**
 * Byte edits between two texts, anchored on unchanged lines that occur once on both sides.
 *
 * @internal
 */
final class LineEdits
{
    /**
     * @var array<\MarkupCarve\Carve\SourcePatch\SourceEdit>
     */
    private array $edits = [];

    /**
     * @var array<string>
     */
    private readonly array $old;

    /**
     * @var array<string>
     */
    private readonly array $new;

    public function __construct(
        private readonly string $before,
        private readonly string $after,
        private readonly Utf8Units $units = new Utf8Units(),
    ) {
        $this->old = $this->lines($before);
        $this->new = $this->lines($after);
    }

    /**
     * @return array<\MarkupCarve\Carve\SourcePatch\SourceEdit>
     */
    public function edits(): array
    {
        if ($this->before === $this->after) {
            return [];
        }
        $this->edits = [];
        $this->plan();

        return $this->edits;
    }

    /**
     * @return array<string> The lines with their line feeds, and a last line without one.
     */
    private function lines(string $text): array
    {
        preg_match_all('/[^\n]*\n|[^\n]+\z/', $text, $matches);

        return $matches[0];
    }

    private function plan(): void
    {
        $oldLocations = $this->uniquePositions($this->old);
        $newLocations = $this->uniquePositions($this->new);
        $offsets = [0];
        foreach ($this->old as $line) {
            $offsets[] = $offsets[count($offsets) - 1] + strlen($line);
        }
        $oldStart = 0;
        $newStart = 0;
        foreach ($this->old as $at => $line) {
            $matched = $newLocations[$line] ?? null;
            if ($oldLocations[$line] !== $at || $matched === null || $matched < $newStart) {
                continue;
            }
            $this->gap($oldStart, $at, $newStart, $matched, $offsets[$oldStart]);
            $oldStart = $at + 1;
            $newStart = $matched + 1;
        }
        $this->gap($oldStart, count($this->old), $newStart, count($this->new), $offsets[$oldStart]);
    }

    /**
     * @param array<string> $lines
     *
     * @return array<string, int> The index of each line that occurs once, and -1 for the others.
     */
    private function uniquePositions(array $lines): array
    {
        $found = [];
        foreach ($lines as $at => $line) {
            $found[$line] = isset($found[$line]) ? -1 : $at;
        }

        return $found;
    }

    private function gap(int $oldStart, int $oldEnd, int $newStart, int $newEnd, int $startOffset): void
    {
        if ($oldEnd - $oldStart !== $newEnd - $newStart) {
            $this->add($this->units->narrow(
                implode('', array_slice($this->old, $oldStart, $oldEnd - $oldStart)),
                implode('', array_slice($this->new, $newStart, $newEnd - $newStart)),
                $startOffset,
            ));

            return;
        }
        $offset = $startOffset;
        for ($at = 0; $at < $oldEnd - $oldStart; $at++) {
            $old = $this->old[$oldStart + $at];
            $this->add($this->units->narrow($old, $this->new[$newStart + $at], $offset));
            $offset += strlen($old);
        }
    }

    private function add(?SourceEdit $edit): void
    {
        if ($edit !== null) {
            $this->edits[] = $edit;
        }
    }
}

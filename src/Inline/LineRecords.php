<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * What the scans of a content that is read in parts tell of its line starts outside every note (C2-I-074): those of the
 * last scan that reached the end of the content, and those of the one that came furthest since, or of a later one that
 * these two did not tell enough.
 *
 * @internal
 */
final class LineRecords
{
    /**
     * The line starts of the current scan, and the last one of them.
     */
    private LineReading $current;

    private ?LineStart $line = null;

    private ?LineReading $whole = null;

    private ?LineReading $near = null;

    private bool $isUntold = false;

    /**
     * The last `%%` the current scan cut a label at, or -1.
     */
    private int $cutTo = -1;

    public function __construct()
    {
        $this->current = new LineReading();
    }

    public function startScan(): void
    {
        $this->current = new LineReading();
        $this->isUntold = false;
        $this->cutTo = -1;
    }

    /**
     * What the current scan read so far does not hold.
     */
    public function forgetScan(): void
    {
        $this->current = new LineReading();
    }

    public function startLine(LineStart $line): void
    {
        $this->line = $line;
        if ($line->at > $this->cutTo) {
            $this->current->start($line);
        }
    }

    public function cut(int $at): void
    {
        $this->cutTo = max($this->cutTo, $at);
    }

    public function close(int $depth): void
    {
        $this->current->close($depth);
    }

    /**
     * The current scan ended at an offset, which may be the end of the whole content, and its notes are settled.
     *
     * @param int $end
     * @param bool $isWhole
     * @param int $peak
     * @param array<int, int> $formed
     */
    public function finishScan(int $end, bool $isWhole, int $peak, array $formed): void
    {
        if (!$isWhole && !$this->isUntold && $end <= ($this->near->end ?? 0)) {
            return;
        }
        $this->current->finish($end, $isWhole, $peak, $formed);
        if ($isWhole) {
            $this->whole = $this->current;
        } else {
            $this->near = $this->current;
        }
        $this->current = new LineReading();
    }

    /**
     * From where on the images that are open at a line start may form, or null where no earlier scan tells.
     */
    public function formsFrom(int $at): ?int
    {
        if ($at <= $this->cutTo || $this->line?->at !== $at) {
            return null;
        }
        $from = $this->whole?->formsFrom($this->line) ?? $this->near?->formsFrom($this->line);
        $this->isUntold = $this->isUntold || $from === null;

        return $from;
    }

    /**
     * Whether an earlier scan tells that no image which is open at the last line start forms behind it.
     */
    public function formsNone(): bool
    {
        return $this->line !== null && ($this->whole?->formsFrom($this->line) === PHP_INT_MAX
            || $this->near?->formsFrom($this->line) === PHP_INT_MAX);
    }

    /**
     * The `%%` at an offset is a comment, so the records hold only behind it.
     */
    public function settle(int $at): void
    {
        foreach ([$this->whole, $this->near] as $lines) {
            if ($lines !== null) {
                $lines->settled = max($lines->settled, $at);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * C2-I-089: the candidate passes that settle which inline footnotes close once the caret pairs inside a closing one
 * read as ordinary brackets, and which notes are text.
 *
 * @internal
 */
final class NotePasses
{
    /**
     * C2-I-089: a note that closes only while another caret pair opens takes bounded narrowing passes.
     *
     * @var int
     */
    public const MAX_PASSES = 8;

    /**
     * Candidate notes by caret offset, with their close, or -1 while one has not closed yet.
     *
     * @var array<int, int>
     */
    public array $candidates;

    /**
     * Notes that are text, by caret offset, with the end of the span in which their caret pairs are ordinary.
     *
     * @var array<int, int>
     */
    public array $textNotes = [];

    /**
     * Whether the passes stopped changing before the bound.
     */
    public bool $settled = false;

    /**
     * C2-I-074: the images a `%%` reads as alt source in, null while it reads so in every image.
     *
     * @var array<int, true>|null
     */
    public ?array $images = null;

    /**
     * How the last pass read a `%%` behind an open image.
     */
    public ?AltReading $lastAlts;

    /**
     * Whether a pass met a `%%` behind an open image.
     */
    public bool $percentSeen = false;

    /**
     * Each `%%` that some scan of the read kept, by its place: what an earlier one read of the notes rests on those too.
     *
     * @var array<int, int>
     */
    public array $kept = [];

    /**
     * The offset of each `%%` that every scan of the read kept.
     *
     * @var array<int, true>
     */
    private array $alwaysKept;

    /**
     * The places of the labels that some scan of the read cut at a `%%`.
     *
     * @var array<int, int>
     */
    private array $cutLabels;

    /**
     * Whether the passes stopped at a `%%` in an image that an earlier scan of this read took as a comment.
     */
    public bool $restarts = false;

    /**
     * The candidates the last pass read with.
     *
     * @var array<int, int>
     */
    public array $lastCandidates = [];

    /**
     * The text notes the last pass read with.
     *
     * @var array<int, int>
     */
    public array $lastTextNotes = [];

    /**
     * @param \MarkupCarve\Carve\Inline\Content $content
     * @param \MarkupCarve\Carve\Inline\InlineContext $ctx
     * @param int $depth
     * @param int $mode
     * @param \MarkupCarve\Carve\Inline\Scanner $open The scan with every caret pair open, the first pass.
     * @param \MarkupCarve\Carve\Inline\AltReading|null $alts Null where the content holds no `%%`.
     * @param bool $percentInImage Whether an earlier scan read a `%%` as alt source before the images were known.
     */
    public function __construct(
        private readonly Content $content,
        private readonly InlineContext $ctx,
        private readonly int $depth,
        private readonly int $mode,
        public readonly Scanner $open,
        private ?AltReading $alts,
        private bool $percentInImage = false,
    ) {
        $this->candidates = $open->noteStates;
        $this->lastAlts = $alts;
        $this->percentSeen = $open->altPercents !== null;
        $this->kept = $open->altPercents->kept ?? [];
        $this->alwaysKept = array_fill_keys($this->kept, true);
        $this->cutLabels = $open->labelCuts;
        $this->narrowImages($open);
    }

    /**
     * C2-I-089 with C2-I-074: each pass narrows the images and the notes together, as carve-js does (`scanInline`);
     * a pass whose images narrowed settles no swallowed note.
     *
     * @param bool $mayRestart Whether to stop where a `%%` is text that an earlier pass cut at: what the notes read is wrong then.
     */
    public function run(bool $mayRestart): self
    {
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $this->lastCandidates = $this->candidates;
            $this->lastTextNotes = $this->textNotes;
            $this->lastAlts = $this->alts();
            $probe = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $this->alts()))
                ->withCandidates($this->candidates, $this->textNotes);
            $probe->scan();
            $this->percentSeen = $this->percentSeen || $probe->altPercents !== null;
            $this->kept += $probe->altPercents->kept ?? [];
            $this->restarts = $mayRestart && $this->wasMisread($probe);
            $this->alts = $this->alts?->withTextOf($probe);
            if ($this->restarts) {
                break;
            }
            $this->alwaysKept = array_intersect_key($this->alwaysKept, array_flip($probe->altPercents->kept ?? []));
            $this->cutLabels += $probe->labelCuts;
            $images = $this->narrowImages($probe);
            $notes = $this->narrow($probe->noteStates, $images ? [] : $probe->swallowedOpen);
            if ((!$notes && !$images) || ($pass + 1 < self::MAX_PASSES && $this->nextPassIdle())) {
                $this->settled = true;

                break;
            }
        }

        return $this;
    }

    /**
     * Whether a `%%` that the last scan shows to be alt text was a comment or cut a label in an earlier one.
     */
    private function wasMisread(Scanner $pass): bool
    {
        foreach ($pass->altPercents?->inImages($pass->formed) ?? [] as $place => $at) {
            if (isset($this->cutLabels[$place]) || (!isset($this->alwaysKept[$at]) && $this->alts?->isText($at) !== true)) {
                return true;
            }
        }

        return false;
    }

    public function alts(): ?AltReading
    {
        return $this->images === null ? $this->alts : ($this->alts ?? new AltReading())->narrowed($this->images);
    }

    /**
     * Whether the next pass would change nothing: with no candidate left it swallows no note, and with no `]` and no
     * image to narrow no note or image can change.
     */
    private function nextPassIdle(): bool
    {
        return $this->candidates === [] && !$this->percentInImage && !str_contains($this->content->t, ']');
    }

    /**
     * Keeps the images of the last pass that formed again, once a `%%` read as alt source; returns whether that
     * changed the set.
     *
     * @param \MarkupCarve\Carve\Inline\Scanner $pass
     *
     * @return bool
     */
    private function narrowImages(Scanner $pass): bool
    {
        $this->percentInImage = $this->percentInImage || $pass->altPercents?->undecided === true;
        if (!$this->percentInImage) {
            return false;
        }
        if ($this->images === null) {
            $this->images = array_fill_keys(array_keys($pass->formed), true);

            return true;
        }
        $before = count($this->images);
        $this->images = array_intersect_key($this->images, $pass->formed);

        return count($this->images) !== $before;
    }

    /**
     * The text notes that closed in the pass they were read in; an unclosed one is read by the plan scan, which
     * keeps its depth (C2-I-118).
     *
     * @return array<int, int>
     */
    public function closedTextNotes(): array
    {
        return array_filter(
            $this->textNotes,
            static fn (int $end, int $start): bool => $end !== $start + 1,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Keeps the candidates of the last pass that closed again, and returns whether that changed the set.
     *
     * @param array<int, int> $observed
     * @param array<int> $swallowedOpen
     *
     * @return bool
     */
    private function narrow(array $observed, array $swallowedOpen): bool
    {
        $changed = false;
        foreach ($this->candidates as $start => $end) {
            $now = $observed[$start] ?? null;
            if ($now === null) {
                continue;
            }
            if ($now >= 0) {
                if ($end < 0) {
                    $this->candidates[$start] = $now;
                }
            } else {
                // One that closed only while a caret pair in it opened is text over that span; one that never
                // closed, not even with its caret pairs ordinary, is text and holds only its `^[`.
                $this->toText($start, $end);
                $changed = true;
            }
        }
        foreach ($observed as $start => $end) {
            if ($end >= 0 && !isset($this->candidates[$start])) {
                $this->candidates[$start] = $end;
                $changed = true;
            }
        }

        return $this->settleSwallowed($swallowedOpen) || $changed;
    }

    private function toText(int $start, int $end): int
    {
        unset($this->candidates[$start]);

        return $this->textNotes[$start] = $end >= 0 ? $end : $start + 1;
    }

    /**
     * A note whose `^[` an enclosing note read as text, and whose `[` stayed open to the end, cannot close either:
     * behind its `^[` every caret pair read as text, as inside it. This settles a run of them in one pass.
     *
     * @param array<int> $swallowedOpen
     *
     * @return bool
     */
    private function settleSwallowed(array $swallowedOpen): bool
    {
        if ($swallowedOpen === []) {
            return false;
        }
        $spans = new TextNoteSpans($this->textNotes);
        $settled = false;
        $reach = -1;
        foreach ($swallowedOpen as $start) {
            if ($start < $reach || !isset($this->candidates[$start]) || $spans->covers($start)) {
                continue;
            }
            $reach = $this->toText($start, $this->candidates[$start]);
            $settled = true;
        }

        return $settled;
    }
}

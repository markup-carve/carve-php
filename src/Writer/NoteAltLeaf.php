<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The alt texts of one leaf block that were written in another form than C2-W-097 names, and the forms still to test:
 * first the named one for all of them, then every form of each alt in turn.
 *
 * @internal
 */
final class NoteAltLeaf
{
    /**
     * The form that read back for each alt, by its index.
     *
     * @var array<int, string>
     */
    private array $settled = [];

    /**
     * @var array<int, string>
     */
    private array $trial = [];

    private int $alt = 0;

    private int $form = -1;

    private bool $open = true;

    /**
     * @param list<\MarkupCarve\Carve\Writer\NoteAlt> $alts In source order.
     */
    public function __construct(private readonly array $alts)
    {
        foreach ($alts as $index => $alt) {
            $this->trial[$index] = $alt->forms[0];
        }
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    /**
     * @return array<int, array{int, string}> The end and the new text of each replaced alt, by its start.
     */
    public function replaced(): array
    {
        $out = [];
        foreach ($this->alts as $index => $alt) {
            if (isset($this->trial[$index])) {
                $out[$alt->start] = [$alt->end, $this->trial[$index]];
            }
        }

        return $out;
    }

    public function decide(bool $readsBack): void
    {
        if ($readsBack) {
            $this->settled = $this->trial;
        }
        if ($this->form < 0) {
            // The named form of a single alt is tested by now.
            $this->form = count($this->alts) === 1 ? 1 : 0;
            $this->open = !$readsBack;
        } elseif ($readsBack) {
            $this->alt++;
            $this->form = 0;
        } else {
            $this->form++;
        }
        if ($this->form >= count($this->alts[$this->alt]->forms ?? [])) {
            $this->alt++;
            $this->form = 0;
        }
        $this->open = $this->open && isset($this->alts[$this->alt]);
        $this->trial = $this->settled;
        if ($this->open) {
            $this->trial[$this->alt] = $this->alts[$this->alt]->forms[$this->form];
        }
    }

    /**
     * Keeps what read back when the rounds end.
     */
    public function settle(): void
    {
        $this->open = false;
        $this->trial = $this->settled;
    }
}

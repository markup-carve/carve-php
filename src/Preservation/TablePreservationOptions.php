<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\OptionArrays;

/**
 * The switches of a table preservation run that are no render option (C2-T-074, C2-T-075).
 */
final readonly class TablePreservationOptions
{
    /**
     * @param int $maxDiagnostics The findings the report keeps; it counts all of them.
     * @param bool $strictPreservation Any finding refuses the run with `CarvePreservationError`.
     * @param bool|null $useColors The ANSI target only: false keeps the layout without SGR sequences.
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $render The HTML target only: the PHP render switches.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function __construct(
        public int $maxDiagnostics = 100,
        public bool $strictPreservation = false,
        public ?bool $useColors = null,
        public ?PhpRender $render = null,
    ) {
        if ($maxDiagnostics < 0) {
            throw new CarveOptionError('maxDiagnostics', 'not a count');
        }
    }

    /**
     * @internal The engine's array form.
     *
     * @return array<string, int|bool>
     */
    public function toArray(): array
    {
        $out = ['maxDiagnostics' => $this->maxDiagnostics, 'strictPreservation' => $this->strictPreservation];
        $out += $this->render === null ? [] : (new OptionArrays())->phpRender($this->render);
        if ($this->useColors !== null) {
            $out['useColors'] = $this->useColors;
        }

        return $out;
    }
}

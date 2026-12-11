<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;

/**
 * A ready patch, or no patch and the diagnostics that refused it (C2-T-066, C2-T-067).
 */
final readonly class SourcePatchResult implements JsonSerializable
{
    /**
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatchStatus $status
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatch|null $patch
     * @param array<\MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic> $diagnostics
     */
    public function __construct(
        public SourcePatchStatus $status,
        public ?SourcePatch $patch,
        public array $diagnostics,
    ) {
    }

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (SourcePatchDiagnostic $d): string => $d->code->value, $this->diagnostics);
    }

    /**
     * @return array{
     *   status: string,
     *   patch?: \MarkupCarve\Carve\SourcePatch\SourcePatch,
     *   diagnostics: array<\MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic>,
     * }
     */
    public function jsonSerialize(): array
    {
        $out = ['status' => $this->status->value];
        if ($this->patch !== null) {
            $out['patch'] = $this->patch;
        }
        $out['diagnostics'] = $this->diagnostics;

        return $out;
    }
}

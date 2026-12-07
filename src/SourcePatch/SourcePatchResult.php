<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;

/**
 * A ready patch, or no patch and the diagnostics that refused it (C2-T-066, C2-T-067).
 */
final class SourcePatchResult implements JsonSerializable
{
    /**
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatchStatus $status
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatch|null $patch
     * @param array<\MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic> $diagnostics
     */
    public function __construct(
        public readonly SourcePatchStatus $status,
        public readonly ?SourcePatch $patch,
        public readonly array $diagnostics,
    ) {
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

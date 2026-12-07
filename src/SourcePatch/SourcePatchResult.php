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
    private function __construct(
        public readonly SourcePatchStatus $status,
        public readonly ?SourcePatch $patch,
        public readonly array $diagnostics,
    ) {
    }

    /**
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatch $patch
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public static function ready(SourcePatch $patch, array $diagnostics = []): self
    {
        return new self(SourcePatchStatus::Ready, $patch, self::converted($diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public static function unresolved(array $diagnostics): self
    {
        return new self(SourcePatchStatus::Unresolved, null, self::converted($diagnostics));
    }

    public static function refused(string $message): self
    {
        return new self(SourcePatchStatus::Unresolved, null, [new SourcePatchDiagnostic('writer-refused', '', $message)]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic>
     */
    private static function converted(array $diagnostics): array
    {
        return array_map(SourcePatchDiagnostic::from(...), array_values($diagnostics));
    }

    /**
     * @return array<string, mixed>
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

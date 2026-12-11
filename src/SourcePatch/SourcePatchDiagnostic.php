<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\RecordCode;

/**
 * A writer or parse diagnostic of a source patch result (C2-T-066): the patch form `{code, path, startOffset?, endOffset?,
 * message}`, not the diagnostics record of `Diagnostic` (C2-A-173).
 */
final readonly class SourcePatchDiagnostic implements JsonSerializable
{
    public function __construct(
        public RecordCode $code,
        public string $path,
        public string $message,
        public ?ByteRange $range = null,
    ) {
    }

    /**
     * @return array<string, string|int>
     */
    public function jsonSerialize(): array
    {
        $out = ['code' => $this->code->value, 'path' => $this->path, 'message' => $this->message];
        if ($this->range !== null) {
            $out['startOffset'] = $this->range->startOffset;
            $out['endOffset'] = $this->range->endOffset;
        }

        return $out;
    }
}

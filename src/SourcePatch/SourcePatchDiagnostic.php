<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;

/**
 * A writer or parse diagnostic of a source patch result (C2-T-066): the patch form `{code, path, startByte?, endByte?,
 * message}`, not the diagnostics record of `Diagnostic` (C2-A-173).
 */
final readonly class SourcePatchDiagnostic implements JsonSerializable
{
    public function __construct(
        public string $code,
        public string $path,
        public string $message,
        public ?int $startByte = null,
        public ?int $endByte = null,
    ) {
    }

    /**
     * @return array<string, string|int>
     */
    public function jsonSerialize(): array
    {
        $out = ['code' => $this->code, 'path' => $this->path, 'message' => $this->message];
        if ($this->startByte !== null && $this->endByte !== null) {
            $out['startByte'] = $this->startByte;
            $out['endByte'] = $this->endByte;
        }

        return $out;
    }
}

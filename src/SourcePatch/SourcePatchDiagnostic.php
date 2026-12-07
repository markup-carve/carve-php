<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * A writer or parse diagnostic of a source patch result, with its byte range where it has one (C2-T-067).
 */
final class SourcePatchDiagnostic implements JsonSerializable
{
    public function __construct(
        public readonly string $code,
        public readonly string $path,
        public readonly string $message,
        public readonly ?int $startByte = null,
        public readonly ?int $endByte = null,
    ) {
    }

    public static function from(Diagnostic $entry): self
    {
        $ranged = $entry->startOffset >= 0 && $entry->endOffset >= 0;

        return new self(
            $entry->code,
            $entry->path ?? '',
            $entry->message,
            $ranged ? $entry->startOffset : null,
            $ranged ? $entry->endOffset : null,
        );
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

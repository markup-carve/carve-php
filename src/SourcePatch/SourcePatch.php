<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;

/**
 * A version 2 source patch (C2-T-066, C2-T-068): SHA-256 fingerprints of the source and target tree, and ordered
 * UTF-8 byte edits.
 */
final class SourcePatch implements JsonSerializable
{
    /**
     * @param int $version
     * @param string $sourceFingerprint
     * @param int $sourceBytes
     * @param string $targetTreeFingerprint
     * @param array<\MarkupCarve\Carve\SourcePatch\SourceEdit> $edits
     */
    public function __construct(
        public readonly int $version,
        public readonly string $sourceFingerprint,
        public readonly int $sourceBytes,
        public readonly string $targetTreeFingerprint,
        public readonly array $edits,
    ) {
    }

    /**
     * @return array{
     *   version: int,
     *   sourceFingerprint: string,
     *   sourceBytes: int,
     *   targetTreeFingerprint: string,
     *   edits: array<\MarkupCarve\Carve\SourcePatch\SourceEdit>,
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'version' => $this->version,
            'sourceFingerprint' => $this->sourceFingerprint,
            'sourceBytes' => $this->sourceBytes,
            'targetTreeFingerprint' => $this->targetTreeFingerprint,
            'edits' => $this->edits,
        ];
    }
}

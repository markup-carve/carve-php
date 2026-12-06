<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use JsonSerializable;

/**
 * One conflict of `Carve::mergeTree()` (C2-T-064): an RFC 6901 pointer into the base tree and its reason.
 */
final class MergeConflict implements JsonSerializable
{
    public function __construct(
        public readonly string $path,
        public readonly ConflictReason $reason,
        public readonly ?string $baseNodeId = null,
        public readonly ?string $oursPath = null,
        public readonly ?string $theirsPath = null,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        $out = ['path' => $this->path, 'reason' => $this->reason->value];
        if ($this->baseNodeId !== null) {
            $out['baseNodeId'] = $this->baseNodeId;
        }
        if ($this->oursPath !== null) {
            $out['oursPath'] = $this->oursPath;
        }
        if ($this->theirsPath !== null) {
            $out['theirsPath'] = $this->theirsPath;
        }

        return $out;
    }
}

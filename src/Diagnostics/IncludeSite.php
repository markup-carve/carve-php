<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use JsonSerializable;

/**
 * One include site of `Diagnostic::$includedBy` (C2-T-020): the file the include node is in, null for the top-level
 * document, and the node's byte range there, null where the tree carries no positions.
 */
final readonly class IncludeSite implements JsonSerializable
{
    public function __construct(
        public ?string $file,
        public ?ByteRange $range,
    ) {
    }

    /**
     * @return array{file?: string, range?: array{startOffset: int, endOffset: int}}
     */
    public function jsonSerialize(): array
    {
        $out = [];
        if ($this->file !== null) {
            $out['file'] = $this->file;
        }
        if ($this->range !== null) {
            $out['range'] = $this->range->jsonSerialize();
        }

        return $out;
    }
}

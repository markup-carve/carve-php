<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * @internal
 */
final class WordPasteItem
{
    public function __construct(
        public readonly string $key,
        public readonly int $level,
        public readonly string $marker,
        public readonly string $tag,
        public readonly ?string $style,
        public readonly ?string $delimiter,
        public readonly ?int $start,
    ) {
    }

    public function withMarker(string $tag, ?string $style, ?string $delimiter, ?int $start): self
    {
        return new self($this->key, $this->level, $this->marker, $tag, $style, $delimiter, $start);
    }
}

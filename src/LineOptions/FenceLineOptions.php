<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\LineOptions;

/**
 * @internal
 */
final readonly class FenceLineOptions
{
    public function __construct(
        public ?string $highlight,
        public bool $lineNumbers,
        public ?string $start,
        public ?string $language = null,
    ) {
    }

    /**
     * @param array<string, true> $existing
     *
     * @return list<string>
     */
    public function attributeParts(array $existing = []): array
    {
        $parts = [];
        if ($this->lineNumbers && !isset($existing['class:line-numbers'])) {
            $parts[] = '.line-numbers';
        }
        if ($this->highlight !== null && !isset($existing['data-highlight'])) {
            $parts[] = 'data-highlight=' . $this->highlight;
        }
        if ($this->start !== null && !isset($existing['data-line-start'])) {
            $parts[] = 'data-line-start=' . $this->start;
        }

        return $parts;
    }
}

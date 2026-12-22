<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use stdClass;

/**
 * A run of text and soft breaks as the data rules read it; declared fields for the same reason as {@see LineRecord}.
 *
 * @internal
 */
final class TextRunRecord extends stdClass
{
    public string $template_text = '';

    public ?string $text = null;

    public function __construct(
        public mixed $type,
        public string $path,
        public mixed $parent,
        public mixed $leaf,
        public int $start,
        public int $end,
        public int $next,
    ) {
    }

    public function precedes(int $index, WalkedNode $item, bool $extension): bool
    {
        // A transform can select adjacent entries in a slot from disjoint parts of the source.
        return $this->next === $index && (!$extension || $this->end === $item->start);
    }

    /**
     * A sibling without a position leaves the run open for the one after it.
     */
    public function passOver(int $index, WalkedNode $item, bool $extension): void
    {
        if ($this->precedes($index, $item, $extension)) {
            $this->next = $index + 1;
        }
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * A paired BBCode tag the reader made, with its content in source order.
 *
 * @internal
 */
final class BbcodeTag
{
    /**
     * Text runs and nested tags.
     *
     * @var array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag>
     */
    public array $children = [];

    /**
     * @param string $name The lower-cased tag name.
     * @param string|null $value The `=` or space value, null when the opener has none.
     * @param int $start The byte offset of the opener in the line-feed-normalized input.
     * @param int $diagnosticStart The diagnostic count before this tag was read.
     * @param bool $literal Whether this structural opener lacks its required parent.
     * @param int $unknownStart The unknown-tag change count before this tag was read.
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $value,
        public readonly int $start,
        public readonly int $diagnosticStart = 0,
        public readonly bool $literal = false,
        public readonly int $unknownStart = 0,
    ) {
    }

    public function is(string ...$names): bool
    {
        return in_array($this->name, $names, true);
    }

    /**
     * The text of the content, tags removed.
     */
    public function text(): string
    {
        $out = '';
        foreach ($this->children as $item) {
            $out .= is_string($item) ? $item : $item->text();
        }

        return $out;
    }
}

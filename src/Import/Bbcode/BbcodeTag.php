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
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $value,
        public readonly int $start,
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
        return self::plainText($this->children);
    }

    /**
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $items
     */
    public static function plainText(array $items): string
    {
        $out = '';
        foreach ($items as $item) {
            $out .= is_string($item) ? $item : $item->text();
        }

        return $out;
    }

    /**
     * @phpstan-assert-if-true \MarkupCarve\Carve\Import\Bbcode\BbcodeTag $item
     *
     * @param \MarkupCarve\Carve\Import\Bbcode\BbcodeTag|string $item
     * @param string ...$names
     */
    public static function isTag(BbcodeTag|string $item, string ...$names): bool
    {
        return $item instanceof self && $item->is(...$names);
    }
}

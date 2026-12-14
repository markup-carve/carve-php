<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * @internal
 */
final class WordPasteFrame
{
    public ?HtmlNode $last = null;

    public ?int $next = null;

    public function __construct(
        public readonly HtmlNode $list,
        public readonly string $key,
        public readonly string $tag,
        public readonly ?string $style,
        public readonly ?string $delimiter,
    ) {
    }

    public function continues(WordPasteItem $item): bool
    {
        return $this->key === $item->key && $this->tag === $item->tag && $this->style === $item->style
            && $this->delimiter === $item->delimiter
            && ($item->start === null || $this->next === null || $item->start === $this->next);
    }
}

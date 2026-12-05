<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * One inline node of the text that stands for the blocks of a caption or a cell (`FlatSlots`).
 *
 * @internal
 */
final class SlotInline
{
    public readonly string $type;

    /**
     * The value of a text.
     */
    public string $value;

    /**
     * @var array<\MarkupCarve\Carve\Writer\SlotInline>|null The content of an inline parent, once it is as parsed.
     */
    public ?array $children = null;

    /**
     * @param array<mixed> $node
     * @param string|null $path Its path in the supplied tree; null for a node the pass made.
     */
    public function __construct(public readonly array $node, public readonly ?string $path)
    {
        $this->type = Inline::str($node, 'type');
        $this->value = $this->type === 'text' ? Inline::str($node, 'value') : '';
    }

    public static function text(string $value): self
    {
        return new self(['type' => 'text', 'value' => $value], null);
    }

    public function isMadeText(): bool
    {
        return $this->path === null && $this->type === 'text';
    }

    public function isBreak(): bool
    {
        return $this->type === 'soft_break' || $this->type === 'hard_break';
    }

    /**
     * A line comment ends its line, so what follows it starts the next one.
     */
    public function endsLine(): bool
    {
        return $this->isBreak() || ($this->type === 'comment' && ($this->node['form'] ?? null) !== 'braced');
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * One inline node of the text that stands for the blocks of a caption or a cell (`FlatSlots`).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SlotInline
{
    /**
     * The value of a text.
     */
    public string $value;

    /**
     * @var array<\MarkupCarve\Carve\Writer\SlotInline>|null The content of an inline parent, once it is as parsed.
     */
    public ?array $children = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string|null $path Its path in the supplied tree; null for a node the pass made.
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $value
     * @param bool $lineComment
     */
    private function __construct(
        public readonly Node|array $node,
        public readonly ?string $path,
        public readonly ?NodeType $type,
        string $value,
        private readonly bool $lineComment,
    ) {
        $this->value = $value;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string|null $path
     */
    public static function of(NodeRead $read, Node|array $node, ?string $path): self
    {
        $type = $read->kind($node);

        return new self(
            $node,
            $path,
            $type,
            $type === NodeType::Text ? $read->str($node, 'value') : '',
            $type === NodeType::Comment && $read->form($node) !== 'braced',
        );
    }

    public static function text(NodeRead $read, string $value): self
    {
        return self::of($read, $read->text($value), null);
    }

    public function isMadeText(): bool
    {
        return $this->path === null && $this->type === NodeType::Text;
    }

    public function isBreak(): bool
    {
        return $this->type === NodeType::SoftBreak || $this->type === NodeType::HardBreak;
    }

    /**
     * A line comment ends its line, so what follows it starts the next one.
     */
    public function endsLine(): bool
    {
        return $this->isBreak() || $this->lineComment;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * One thing the parse gave a meaning: an attribute, a raw value, a target, or a node of a type.
 *
 * @internal
 */
final readonly class LiveConstruct
{
    /**
     * @param string $key
     * @param \MarkupCarve\Carve\Writer\LivePart $part
     * @param bool $isActive Whether it acts on the page or takes content over: it weighs more than an element that only shows text.
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param array{int, int}|null $range The nearest range around the node: its own, or that of a node above it (C2-A-158).
     * @param bool $hasOwnRange
     * @param \MarkupCarve\Carve\Writer\LivePlace $place
     * @param string $context The first letters at and behind the node, which tell equal constructs apart.
     * @param string $trail The last letters up to where the attributes of the node stand. They lead to the same place in the tree.
     * @param int|null $copiedEnd Where the copied citation ends that a reference took as its label.
     */
    public function __construct(
        public string $key,
        public LivePart $part,
        public bool $isActive,
        public NodeType $type,
        public ?array $range,
        public bool $hasOwnRange,
        public LivePlace $place,
        public string $context = '',
        public string $trail = '',
        public ?int $copiedEnd = null,
    ) {
    }

    public function withLetters(string $context, string $trail): self
    {
        $at = [$this->type, $this->range, $this->hasOwnRange, $this->place];

        return new self($this->key, $this->part, $this->isActive, ...[...$at, $context, $trail]);
    }

    public function behindCopied(int $end): self
    {
        $at = [$this->type, $this->range, $this->hasOwnRange, $this->place];

        return new self($this->key, $this->part, $this->isActive, ...[...$at, $this->context, $this->trail, $end]);
    }

    public function contextKey(): string
    {
        return $this->context . ' ' . $this->key;
    }

    /**
     * What tells the construct from the others of its tree. Equal ones of one node stand in the same place.
     */
    public function id(): string
    {
        return spl_object_id($this->place) . ' ' . $this->key;
    }

    /**
     * The key without the value of a raw node, of which a text only spells the format.
     */
    public function spelledKey(): string
    {
        return $this->part === LivePart::Raw ? implode(' ', array_slice(explode(' ', $this->key, 3), 0, 2)) : $this->key;
    }

    public function typedKey(): string
    {
        return $this->type->value . ' ' . $this->key;
    }
}

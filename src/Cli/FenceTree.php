<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;

/**
 * The tree of a source, to find where a fix changed more than the attributes of its code block.
 *
 * @internal
 */
final class FenceTree
{
    /**
     * @var array<string, true>
     */
    private const PLACES = ['pos' => true, 'segments' => true, 'srcByteLength' => true];

    private readonly Document $document;

    /**
     * The ranges of the innermost nodes that differ.
     *
     * @var list<array{int, int}>
     */
    private array $differing = [];

    /**
     * @var array<int, list<string>>
     */
    private array $expected = [];

    /**
     * @var array<class-string, list<string>>
     */
    private array $names = [];

    public function __construct(string $source)
    {
        $this->document = Carve::parse($source);
    }

    /**
     * The ranges of the innermost nodes that differ in the other tree, apart from places and the expected attributes.
     *
     * @param self $after
     * @param array<int, list<string>> $expected The attributes that each code block gets, by its start.
     *
     * @return list<array{int, int}>
     */
    public function differences(self $after, array $expected): array
    {
        $this->differing = [];
        $this->expected = $expected;
        $this->compareObjects($this->document, $after->document, [0, PHP_INT_MAX]);

        return $this->differing;
    }

    /**
     * @return list<array{int, int, list<string>}> The start, the end and the attributes of each code block, in source order.
     */
    public function codeBlocks(): array
    {
        $blocks = [];
        foreach ((new NodeWalker($this->document))->filter(CodeBlock::class) as $block) {
            if ($block instanceof CodeBlock && $block->pos !== null) {
                $blocks[] = [$block->pos->startOffset, $block->pos->endOffset, $this->parts($block->attrs)];
            }
        }
        sort($blocks);

        return $blocks;
    }

    /**
     * @param object $before A node or a value of one.
     * @param object $after
     * @param array{int, int} $around The range of the node that holds the two.
     */
    private function compareObjects(object $before, object $after, array $around): void
    {
        $pos = $this->value($before, 'pos');
        $around = $pos instanceof Position ? [$pos->startOffset, $pos->endOffset] : $around;
        if ($before::class !== $after::class) {
            $this->differing[] = $around;

            return;
        }
        $parts = $before instanceof CodeBlock ? $this->expected[$around[0]] ?? [] : [];
        foreach ($this->names[$before::class] ??= array_keys(get_object_vars($before)) as $name) {
            if ($name === 'attrs' && $before instanceof CodeBlock) {
                $this->compare($this->withParts($before->attrs, $parts), $this->value($after, $name), $around);
            } elseif (!isset(self::PLACES[$name])) {
                $this->compare($this->value($before, $name), $this->value($after, $name), $around);
            }
        }
    }

    /**
     * @param object|array<object|array<string>|string>|string|float|int|bool|null $before
     * @param object|array<object|array<string>|string>|string|float|int|bool|null $after
     * @param array{int, int} $around
     */
    private function compare(
        object|array|string|float|int|bool|null $before,
        object|array|string|float|int|bool|null $after,
        array $around,
    ): void {
        if ($before === $after) {
            return;
        }
        if (is_object($before) && is_object($after)) {
            $this->compareObjects($before, $after, $around);
        } elseif (is_array($before) && is_array($after) && array_keys($before) === array_keys($after)) {
            foreach ($before as $at => $value) {
                $this->compare($value, $after[$at], $around);
            }
        } else {
            $this->differing[] = $around;
        }
    }

    /**
     * One property by its name: `get_object_vars()` leaves a table in each object, which the tree then holds.
     *
     * @return object|array<object|array<string>|string>|string|float|int|bool|null
     */
    private function value(object $owner, string $name): object|array|string|float|int|bool|null
    {
        /** @var object|array<object|array<string>|string>|string|float|int|bool|null $value */
        $value = $owner->{$name} ?? null;

        return $value;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param list<string> $parts
     */
    private function withParts(?Attributes $attrs, array $parts): ?Attributes
    {
        if ($parts === []) {
            return $attrs;
        }
        $classes = $attrs->classes ?? [];
        $keyValues = $attrs->keyValues ?? [];
        foreach ($parts as $part) {
            if ($part[0] === '.') {
                $classes[] = substr($part, 1);
            } else {
                [$key, $value] = explode('=', $part, 2) + ['', ''];
                $keyValues[] = [$key, $value];
            }
        }

        return new Attributes($attrs?->id, $classes === [] ? null : $classes, $keyValues === [] ? null : $keyValues);
    }

    /**
     * The classes and the keys with their values, as an attribute line writes the moved ones.
     *
     * @return list<string>
     */
    private function parts(?Attributes $attrs): array
    {
        $parts = [];
        foreach ($attrs->classes ?? [] as $class) {
            $parts[] = '.' . $class;
        }
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            $parts[] = $key . '=' . $value;
        }

        return $parts;
    }
}

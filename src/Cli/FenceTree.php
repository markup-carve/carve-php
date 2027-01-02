<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\DeepJson;
use stdClass;

/**
 * The tree of a source as JSON objects, to find where a fix changed more than the attributes of its code block.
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
        $all = [0, PHP_INT_MAX];
        if (count($this->document->children) !== count($after->document->children)) {
            return [$all];
        }
        $this->compareNodes($this->json($this->document->withChildren([])), $this->json($after->document->withChildren([])), $all);
        foreach ($this->document->children as $at => $child) {
            $this->compareNodes($this->block($child), $after->block($after->document->children[$at]), $all);
        }

        return $this->differing;
    }

    /**
     * One top-level block at a time: the objects of a whole document take many times the memory of its nodes. The length of
     * the source sets how much the abbreviations may expand.
     */
    private function block(BlockContent $child): stdClass
    {
        return $this->json(new Document([$child], srcByteLength: $this->document->srcByteLength));
    }

    private function json(Document $document): stdClass
    {
        return (object)DeepJson::decode(Carve::encodeTree($document));
    }

    /**
     * @return list<array{int, int, list<string>}> The start, the end and the attributes of each code block, in source order.
     */
    public function codeBlocks(): array
    {
        $blocks = [];
        foreach ($this->document->children as $child) {
            array_push($blocks, ...$this->codeBlocksOf($this->block($child)));
        }
        sort($blocks);

        return $blocks;
    }

    /**
     * @return list<array{int, int, list<string>}>
     */
    private function codeBlocksOf(stdClass $root): array
    {
        $blocks = [];
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            $fields = $this->fields($node);
            $range = ($fields['type'] ?? null) === 'code_block' ? $this->range($node) : null;
            if ($range !== null) {
                $blocks[] = [...$range, $this->parts($fields['attrs'] ?? null)];
            }
            foreach ($fields as $value) {
                foreach (is_array($value) ? $value : [$value] as $child) {
                    if ($child instanceof stdClass) {
                        $pending[] = $child;
                    }
                }
            }
        }

        return $blocks;
    }

    /**
     * @param \stdClass $before
     * @param \stdClass $after
     * @param array{int, int} $around The range of the node that holds the two.
     */
    private function compareNodes(stdClass $before, stdClass $after, array $around): void
    {
        $around = $this->range($before) ?? $around;
        $own = $this->fields($before);
        $parts = ($own['type'] ?? null) === 'code_block' ? $this->expected[$around[0]] ?? [] : [];
        if ($parts !== []) {
            $own['attrs'] = $this->withParts($own['attrs'] ?? null, $parts);
        }
        $other = $this->fields($after);
        foreach (array_keys($own + $other) as $key) {
            if (!isset(self::PLACES[$key])) {
                $this->compare($own[$key] ?? null, $other[$key] ?? null, $around);
            }
        }
    }

    /**
     * @param \stdClass|array<\stdClass|array<string>|string>|string|float|int|bool|null $before
     * @param \stdClass|array<\stdClass|array<string>|string>|string|float|int|bool|null $after
     * @param array{int, int} $around
     */
    private function compare(
        stdClass|array|string|float|int|bool|null $before,
        stdClass|array|string|float|int|bool|null $after,
        array $around,
    ): void {
        if ($before instanceof stdClass && $after instanceof stdClass) {
            $this->compareNodes($before, $after, $around);
        } elseif (is_array($before) && is_array($after) && count($before) === count($after)) {
            foreach ($before as $at => $value) {
                $this->compare($value, $after[$at] ?? null, $around);
            }
        } elseif ($before !== $after) {
            $this->differing[] = $around;
        }
    }

    /**
     * @return array{int, int}|null The offsets of a node.
     */
    private function range(stdClass $node): ?array
    {
        $pos = isset($node->type) ? $node->pos ?? null : null;

        return $pos instanceof stdClass && is_int($pos->startOffset ?? null) && is_int($pos->endOffset ?? null)
            ? [$pos->startOffset, $pos->endOffset] : null;
    }

    /**
     * @return array<string, \stdClass|array<\stdClass|array<string>|string>|string|float|int|bool|null>
     */
    private function fields(stdClass $node): array
    {
        /** @var array<string, \stdClass|array<\stdClass|array<string>|string>|string|float|int|bool|null> $fields */
        $fields = get_object_vars($node);

        return $fields;
    }

    /**
     * @param \stdClass|array<\stdClass|array<string>|string>|string|float|int|bool|null $attrs
     * @param list<string> $parts
     */
    private function withParts(stdClass|array|string|float|int|bool|null $attrs, array $parts): stdClass
    {
        /** @var array{classes?: list<string>, keyValues?: list<array{string, string}>} $fields */
        $fields = $attrs instanceof stdClass ? get_object_vars($attrs) : [];
        foreach ($parts as $part) {
            if ($part[0] === '.') {
                $fields['classes'][] = substr($part, 1);
            } else {
                [$key, $value] = explode('=', $part, 2) + ['', ''];
                $fields['keyValues'][] = [$key, $value];
            }
        }

        return (object)$fields;
    }

    /**
     * The classes and the keys with their values, as an attribute line writes the moved ones.
     *
     * @param \stdClass|array<\stdClass|array<string>|string>|string|float|int|bool|null $attrs
     *
     * @return list<string>
     */
    private function parts(stdClass|array|string|float|int|bool|null $attrs): array
    {
        /** @var array{classes?: list<string>, keyValues?: list<array{string, string}>} $fields */
        $fields = $attrs instanceof stdClass ? get_object_vars($attrs) : [];
        $parts = [];
        foreach ($fields['classes'] ?? [] as $class) {
            $parts[] = '.' . $class;
        }
        foreach ($fields['keyValues'] ?? [] as [$key, $value]) {
            $parts[] = $key . '=' . $value;
        }

        return $parts;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use stdClass;
use function is_array;
use function is_string;

/**
 * The depth test of `TreeReader::read()` (C2-A-171) on a tree in array form, apart from the reader: an import checks
 * the depth of every tree it builds and reads only some of them.
 *
 * @internal
 */
final class TreeDepth
{
    /**
     * C2-B-190: the containers that count one level each.
     *
     * @var array<string, true>
     */
    public const CONTAINERS = [
        'block_quote' => true,
        'list' => true,
        'list_item' => true,
        'definition_list' => true,
        'definition_description' => true,
        'footnote' => true,
        'div' => true,
        'admonition' => true,
        'directive' => true,
        'figure_group' => true,
        'section' => true,
    ];

    /**
     * C2-I-118: every inline node with children counts one level of its inline content.
     *
     * @var array<string, true>
     */
    public const INLINE = [
        'emphasis' => true,
        'strong' => true,
        'span' => true,
        'link' => true,
        'image' => true,
        'delete' => true,
        'insert' => true,
        'underline' => true,
        'strike' => true,
        'subscript' => true,
        'superscript' => true,
        'highlight' => true,
        'small_caps' => true,
        'inline_footnote' => true,
        'inline_extension' => true,
        'citation' => true,
        'ruby' => true,
        'ruby_pair' => true,
        'xref' => true,
        'abbreviation' => true,
        'autolink' => true,
        'mention' => true,
        'tag' => true,
        'text' => true,
        'code' => true,
    ];

    /**
     * Node fields whose values are not walked for child nodes.
     *
     * @var array<string, true>
     */
    public const OPAQUE_FIELDS = [
        'data' => true,
        'props' => true,
        'payload' => true,
        'source' => true,
        'resources' => true,
        'extensions' => true,
    ];

    private ?stdClass $original = null;

    private int $branchDepth = Tables::INLINE_DEPTH;

    public function __construct(private readonly Document|Node|null $view = null)
    {
    }

    /**
     * C2-N-093, C2-X-054: a copy joins independently bounded contents. The reader visits a parent before
     * its descendants, so the boundary parent sets the depth for just its branch. A transform may remove
     * wrappers within that branch. An ordinary tree read has no expanded view to compare against.
     */
    public function admits(int $level, stdClass $node, string $path): bool
    {
        if ($level === Tables::INLINE_DEPTH && $this->view !== null && isset($node->children)) {
            $this->original ??= $this->originalView($this->view);
            $before = $this->branch($this->original, $path);
            $this->branchDepth = $before !== null && $before->type === $node->type
                ? $this->deepest($before)
                : Tables::INLINE_DEPTH;
        }

        return $level <= $this->branchDepth;
    }

    private function originalView(Document|Node $view): stdClass
    {
        $json = $view instanceof Document
            ? TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($view))
            : TreeEncoder::json($view, null);
        $root = json_decode($json, false, TreeReader::JSON_DEPTH, JSON_THROW_ON_ERROR);
        assert($root instanceof stdClass);

        return $root;
    }

    /**
     * Follow the same JSON pointer in the input view. A newly inserted branch has no prior depth.
     */
    private function branch(stdClass $root, string $path): ?stdClass
    {
        $value = $root;
        foreach (explode('/', substr($path, 1)) as $part) {
            $key = str_replace(['~1', '~0'], ['/', '~'], $part);
            $value = match (true) {
                $value instanceof stdClass => $value->{$key} ?? null,
                is_array($value) => $value[$key] ?? null,
                default => null,
            };
        }

        return $value instanceof stdClass && isset($value->type) ? $value : null;
    }

    private function deepest(stdClass $parent): int
    {
        $pending = [[get_object_vars($parent), Tables::INLINE_DEPTH]];
        $max = Tables::INLINE_DEPTH;
        while ($pending !== []) {
            [$node, $level] = array_pop($pending);
            foreach (self::arrayNodes($node) as $child) {
                $type = $child['type'] ?? null;
                if (is_string($type) && isset(self::INLINE[$type])) {
                    $next = $level + (int)isset($child['children']);
                    $max = max($max, $next);
                    $pending[] = [$child, $next];
                }
            }
        }

        return $max;
    }

    /**
     * Whether a tree in array form is deeper than `TreeReader::read()` takes, counted as it counts, without encoding or
     * decoding it.
     *
     * @param array<string, mixed> $tree
     */
    public static function exceeds(array $tree): bool
    {
        // Parallel lists, as in `checkTree()`: a three-item array per pending node costs about 200 bytes.
        $nodes = [$tree];
        $levels = [0, 0];
        while ($nodes !== []) {
            $node = array_pop($nodes);
            $inlines = array_pop($levels) ?? 0;
            $blocks = array_pop($levels) ?? 0;
            $type = is_string($node['type'] ?? null) ? $node['type'] : '';
            if (isset(self::INLINE[$type])) {
                $inlines += isset($node['children']) ? 1 : 0;
            } else {
                $inlines = 0;
                $blocks += isset(self::CONTAINERS[$type]) ? 1 : 0;
            }
            if ($blocks > Tables::BLOCK_DEPTH || $inlines > Tables::INLINE_DEPTH) {
                return true;
            }
            if ($type === 'include') {
                $blocks = 0;
            }
            foreach (self::arrayNodes($node) as $child) {
                $nodes[] = $child;
                $levels[] = $blocks;
                $levels[] = $inlines;
            }
        }

        return false;
    }

    /**
     * The nodes in the fields of a node in array form, as `TreeReader::pushNodes()` finds them.
     *
     * @param array<mixed> $node
     *
     * @return array<array<mixed>>
     */
    private static function arrayNodes(array $node): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (isset(self::OPAQUE_FIELDS[$key])) {
                continue;
            }
            $value = $value instanceof stdClass ? get_object_vars($value) : $value;
            if (!is_array($value)) {
                continue;
            }
            $pending = [$value];
            while ($pending !== []) {
                $current = array_pop($pending);
                $current = $current instanceof stdClass ? get_object_vars($current) : $current;
                if (is_string($current['type'] ?? null)) {
                    $out[] = $current;

                    continue;
                }
                foreach ($current as $item) {
                    if (is_array($item) || $item instanceof stdClass) {
                        $pending[] = $item;
                    }
                }
            }
        }

        return $out;
    }
}

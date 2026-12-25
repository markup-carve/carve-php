<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use stdClass;
use function in_array;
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
     * C2-X-030, C2-X-031: the nested extension nodes a reader takes, qualified and unqualified ones counted apart.
     *
     * @var int
     */
    public const EXTENSIONS = 32;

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

    /**
     * Depths of inline parents beyond a single content and of extension nodes past the limit, grouped by the fields
     * the node retains.
     *
     * @var array<string, list<int>>
     */
    private array $needed = [];

    /**
     * Intern each sequence of inline parents through the content boundary. The reader and the
     * original walk both visit a parent before its descendants, independently of sibling order.
     *
     * @var array<string, int>
     */
    private array $prefixes = [];

    /**
     * @var array<int, int> Prefix id at each open inline level.
     */
    private array $ancestry = [0];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document|\MarkupCarve\Carve\Node|null $view The view the tree was made from.
     * @param bool $ownView The tree is a view of the engine or a part of one, so snippet copies nest as deep as they do.
     */
    public function __construct(private readonly Document|Node|null $view = null, private readonly bool $ownView = false)
    {
    }

    /**
     * C2-N-093, C2-X-054: only a view can already contain parents deeper than a single inline content.
     */
    public function admits(int $level, stdClass $node): bool
    {
        if ($this->ownView) {
            return true;
        }
        if ($this->view === null) {
            return $level <= Tables::INLINE_DEPTH;
        }
        if ($level > 0 && isset($node->children)) {
            $key = $this->parentKey($node, $level);
            if ($key !== null) {
                $this->needed[$key][] = $level;
            }
        }

        return true;
    }

    /**
     * C2-X-030, C2-X-031: snippet copies can nest extension nodes in a view deeper than a reader takes. A transform may
     * return those nodes as deep as they stood, which `retained()` compares.
     */
    public function admitsExtension(int $qualified, int $unqualified, stdClass $node): bool
    {
        $level = $unqualified ?: $qualified;
        if ($level <= self::EXTENSIONS || $this->ownView) {
            return true;
        }
        if ($this->view === null) {
            return false;
        }
        $this->needed[$this->extensionKey($node)][] = $level;

        return true;
    }

    private function isExtension(stdClass $node): bool
    {
        return in_array($node->type ?? null, ['inline_extension', 'block_extension'], true);
    }

    /**
     * No content of a parent has this prefix, so an extension level is compared with extension levels only.
     */
    private function extensionKey(stdClass $node): string
    {
        return 'extension:' . TreeEncoder::canonical([$node->type, $node->attrs ?? null, $node->name ?? null]);
    }

    /**
     * The levels of qualified and unqualified extension nodes at a node, from those of its parent, as
     * `TreeReaderChecks::checkTree()` counts them.
     *
     * @param \stdClass $node
     * @param array{int, int} $levels
     *
     * @return array{int, int}
     */
    private function extensionLevels(stdClass $node, array $levels): array
    {
        if (!$this->isExtension($node)) {
            return [$levels[0], 0];
        }

        return is_string($node->name ?? null) && str_contains($node->name, '.') ? [$levels[0] + 1, 0] : [$levels[0], $levels[1] + 1];
    }

    private function decoded(Document|Node $view): stdClass
    {
        $json = $view instanceof Document
            ? TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($view))
            : TreeEncoder::json($view, null);
        $root = DeepJson::decode($json);
        assert($root instanceof stdClass);

        return $root;
    }

    /**
     * Compare deepest first. Each retained parent may move up when a wrapper disappears, but cannot
     * account for two parents or move deeper. Inserting a preceding block does not affect the match.
     */
    public function retained(): bool
    {
        if ($this->needed === [] || $this->view === null) {
            return true;
        }
        $original = $this->originalLevels($this->view);
        foreach ($this->needed as $key => $levels) {
            $before = $original[$key] ?? [];
            rsort($before);
            rsort($levels);
            foreach ($levels as $i => $level) {
                if ($level > ($before[$i] ?? 0)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Match the parent itself, not the text of its children or the derived props a transform edits.
     * Beyond the boundary a wrapper can disappear, so compare those parents by depth within their
     * original chain of enclosing inline nodes.
     */
    private function parentKey(stdClass $node, int $level): ?string
    {
        $prefix = $this->ancestry[min($level - 1, Tables::INLINE_DEPTH)];
        $key = $prefix . ':' . TreeEncoder::canonical([$node->type, $node->attrs ?? null, $node->name ?? null]);
        if ($level > Tables::INLINE_DEPTH) {
            return $key;
        }
        $this->ancestry[$level] = $this->prefixes[$key] ??= count($this->prefixes) + 1;

        return null;
    }

    /**
     * @return array<string, list<int>>
     */
    private function originalLevels(Document|Node $view): array
    {
        $pending = [[get_object_vars($this->decoded($view)), 0, [0, 0]]];
        $levels = [];
        while ($pending !== []) {
            [$node, $level, $extensions] = array_pop($pending);
            $type = $node['type'] ?? null;
            $extension = (object)$node;
            $extensions = $this->extensionLevels($extension, $extensions);
            $nested = $extensions[1] ?: $extensions[0];
            if ($nested > self::EXTENSIONS && $this->isExtension($extension)) {
                $levels[$this->extensionKey($extension)][] = $nested;
            }
            if (!is_string($type) || !isset(self::INLINE[$type])) {
                $level = 0;
            } elseif (isset($node['children'])) {
                $key = $this->parentKey((object)$node, ++$level);
                if ($key !== null) {
                    $levels[$key][] = $level;
                }
            }
            foreach (self::arrayNodes($node) as $child) {
                $pending[] = [$child, $level, $extensions];
            }
        }

        return $levels;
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

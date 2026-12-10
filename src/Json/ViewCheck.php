<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use stdClass;
use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_object;
use function is_string;

/**
 * A shortcut for `TreeReader::checkTreeOf()` on a tree of nodes: the schema checks compiled into closures that read
 * the nodes as `TreeEncoder` would write them, and the tree checks of `TreeReader::checkTree()` beside them.
 *
 * `passes()` is true only where the full check passes. It answers false, and the caller runs the full check, for
 * every tree it does not mirror exactly: a float, invalid UTF-8, an object other than a node or attributes, a node
 * type with checks of its own (tables, includes, extensions, autolinks, smart punctuation, abbreviation expansions),
 * annotation ids, or nesting near the JSON depth limit. The schema closures follow `SchemaValidator` keyword for
 * keyword on the keywords `CompiledSchema` reads.
 *
 * @internal
 */
final class ViewCheck
{
    use ViewCheckSchema;

    /**
     * Node types `TreeReader::typeChecks()` or the tab and extension checks look into.
     *
     * @var array<string, true>
     */
    private const OWN_CHECKS = [
        'include' => true,
        'table' => true,
        'table_head' => true,
        'table_body' => true,
        'table_foot' => true,
        'table_cell' => true,
        'autolink' => true,
        'smart_punctuation' => true,
        'block_extension' => true,
        'inline_extension' => true,
    ];

    /**
     * C2-A-219: 2^53, beyond which an integer may have no binary64 value of its own; the full check decides it.
     *
     * @var int
     */
    private const EXACT_INTEGER = 9007199254740992;

    /**
     * @var array<int, \Closure(mixed, self): bool>
     */
    private static array $compiled = [];

    /**
     * @var array<string, \stdClass|bool>
     */
    private static array $refs = [];

    private static ?stdClass $root = null;

    /**
     * The fields of each node as `TreeEncoder` writes them, by object id, for one check.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $fields = [];

    /**
     * The template of each copy, by object id of the copy.
     *
     * @var array<int, \MarkupCarve\Carve\Node>
     */
    private array $copies = [];

    /**
     * The templates, by object id, with the item checks each one passed.
     *
     * @var array<int, array<int, true>>
     */
    private array $templates = [];

    /**
     * The block count, inline count and depth each template was walked with, by object id.
     *
     * @var array<int, array<string, true>>
     */
    private array $walked = [];

    /**
     * @param \MarkupCarve\Carve\Node $tree
     * @param array<string, mixed> $options The options of `TreeReader::check()`.
     * @param array<int, array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node}> $copies Children of `$tree` that hold
     *   the same values as another node, with that template, by object id of the copy: the check
     *   reads the template in place of each copy, once per place.
     *
     * @return bool
     */
    public static function passes(Node $tree, array $options, array $copies = []): bool
    {
        if (array_key_exists('annotations', $options) || $tree->type !== 'document') {
            return false;
        }
        $check = new self();
        foreach ($copies as $id => [, $template]) {
            $check->copies[$id] = $template;
            $check->templates[spl_object_id($template)] = [];
        }
        try {
            $fields = $check->fieldsOf($tree);
            if (array_key_exists('document', $fields)) {
                return false;
            }
            $declared = self::declared($fields['extensions'] ?? null, $options);
            if ($declared === null || !$check->treeChecks($tree, $declared)) {
                return false;
            }
            $schema = TreeReader::schema();

            return self::compile($schema)($tree, $check);
        } catch (Unmirrored) {
            return false;
        }
    }

    /**
     * `TreeReader::declarations()` of a root without an envelope, or null where it throws or reads values the schema
     * has not checked yet.
     *
     * @param mixed $extensions
     * @param array<string, mixed> $options
     *
     * @return array<string, true>|null
     */
    private static function declared(mixed $extensions, array $options): ?array
    {
        $names = [];
        $implementations = $options['extensions'] ?? [];
        foreach (is_array($extensions) ? $extensions : [] as $item) {
            if (!$item instanceof stdClass || !is_string($item->name ?? null) || !is_bool($item->required ?? null)) {
                return null;
            }
            if (isset($names[$item->name])) {
                return null;
            }
            $names[$item->name] = true;
            $implemented = is_array($implementations) ? ($implementations[$item->name] ?? null) : null;
            if ($item->required && $implemented !== ($item->version ?? null)) {
                return null;
            }
        }

        return $extensions === null || is_array($extensions) ? $names : null;
    }

    /**
     * The walk of `TreeReader::checkTree()`: attribute keys, data and props, and the depth counts.
     *
     * @param \MarkupCarve\Carve\Node $tree
     * @param array<string, true> $declared
     *
     * @return bool
     */
    private function treeChecks(Node $tree, array $declared): bool
    {
        // Each entry: the node, its block and inline counts, and the JSON depth of its object.
        $pending = [[$tree, 0, 0, 1]];
        while ($pending !== []) {
            [$node, $blocks, $inlines, $depth] = array_pop($pending);
            if ($this->templates !== [] && $this->walkedBefore($node, $blocks . ':' . $inlines . ':' . $depth)) {
                continue;
            }
            $type = $node->type;
            if (isset(self::OWN_CHECKS[$type])) {
                return false;
            }
            $fields = $this->fieldsOf($node);
            if (!self::nodeChecks($type, $fields, $declared)) {
                return false;
            }
            if (isset(TreeReader::INLINE[$type])) {
                $inlines += isset($fields['children']) ? 1 : 0;
            } else {
                $inlines = 0;
                $blocks += isset(TreeReader::CONTAINERS[$type]) ? 1 : 0;
            }
            if ($blocks > Tables::BLOCK_DEPTH || $inlines > Tables::INLINE_DEPTH) {
                return false;
            }
            if (!self::pushFields($fields, $blocks, $inlines, $depth, $pending)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a template was walked with the same counts before, which walks the same nodes with the same counts.
     */
    private function walkedBefore(Node $node, string $place): bool
    {
        $id = spl_object_id($node);
        if (!isset($this->templates[$id])) {
            return false;
        }
        if (isset($this->walked[$id][$place])) {
            return true;
        }
        $this->walked[$id][$place] = true;

        return false;
    }

    /**
     * Pushes the nodes of each field onto the walk; false where the walk cannot follow.
     *
     * @param array<string, mixed> $fields
     * @param int $blocks
     * @param int $inlines
     * @param int $depth
     * @param array<array{\MarkupCarve\Carve\Node, int, int, int}> $pending
     *
     * @return bool
     */
    private static function pushFields(array $fields, int $blocks, int $inlines, int $depth, array &$pending): bool
    {
        foreach ($fields as $key => $value) {
            if (!is_array($value) && !is_object($value)) {
                continue;
            }
            // The `children` case of nodesOfField() without the list of pairs.
            if ($key === 'children' && is_array($value) && $depth + 2 < TreeReader::JSON_DEPTH - 1) {
                for ($i = count($value) - 1; $i >= 0; $i--) {
                    $child = $value[$i] ?? null;
                    if ($child instanceof Node) {
                        $pending[] = [$child, $blocks, $inlines, $depth + 2];
                    } elseif (is_array($child) || is_object($child)) {
                        return false;
                    }
                }

                continue;
            }
            $found = self::nodesOfField($key, $value, $depth);
            if ($found === null) {
                return false;
            }
            foreach ($found as [$child, $childDepth]) {
                $pending[] = [$child, $blocks, $inlines, $childDepth];
            }
        }

        return true;
    }

    /**
     * The nodes `TreeReader::pushNodes()` takes from one field, last first, or null where the walk cannot follow.
     *
     * @param string $key
     * @param mixed $value
     * @param int $depth The JSON depth of the node object.
     *
     * @return array<array{\MarkupCarve\Carve\Node, int}>|null
     */
    private static function nodesOfField(string $key, mixed $value, int $depth): ?array
    {
        if (isset(TreeReader::OPAQUE_FIELDS[$key])) {
            return self::shallow($value, $depth + 1) ? [] : null;
        }
        if ($value instanceof Node) {
            return [[$value, $depth + 1]];
        }
        if (!is_array($value) && !$value instanceof stdClass) {
            return [];
        }
        if ($key === 'children' && is_array($value) && $depth + 2 < TreeReader::JSON_DEPTH - 1) {
            $out = [];
            for ($i = count($value) - 1; $i >= 0; $i--) {
                $child = $value[$i] ?? null;
                if ($child instanceof Node) {
                    $out[] = [$child, $depth + 2];
                } elseif (is_array($child) || is_object($child)) {
                    return null;
                }
            }

            return $out;
        }
        $found = [];

        return self::nodesIn($value, $depth + 1, $found) ? array_reverse($found) : null;
    }

    /**
     * `checkNode()` without throwing: unique attribute keys, declared data keys, no node in data or props.
     *
     * @param string $type
     * @param array<string, mixed> $fields
     * @param array<string, true> $declared
     *
     * @return bool
     */
    private static function nodeChecks(string $type, array $fields, array $declared): bool
    {
        if (!isset($fields['attrs']) && !isset($fields['data']) && !isset($fields['props'])) {
            return true;
        }
        $attrs = $fields['attrs'] ?? null;
        $seen = [];
        foreach ($attrs instanceof stdClass && is_array($attrs->keyValues ?? null) ? $attrs->keyValues : [] as $pair) {
            if (!is_array($pair) || !is_string($pair[0] ?? null)) {
                return false;
            }
            $key = strtolower($pair[0]);
            if ($type === 'span' && $pair[0] === $key && in_array($key, ['abbr', 'time', 'kbd'], true)) {
                $key = 'semantic:' . $key;
            }
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
        }
        if (array_key_exists('data', $fields)) {
            if (!$fields['data'] instanceof stdClass) {
                return false;
            }
            foreach (get_object_vars($fields['data']) as $key => $value) {
                if (!isset($declared[$key]) || $key === 'carve.annotation' || !self::opaque($value)) {
                    return false;
                }
            }
        }

        return !array_key_exists('props', $fields) || self::opaque($fields['props']);
    }

    /**
     * `TreeReader::opaque()` without throwing: no object with a string `type` inside.
     */
    private static function opaque(mixed $value): bool
    {
        if ($value instanceof Node) {
            return false;
        }
        if ($value instanceof stdClass) {
            if (isset($value->type) && is_string($value->type)) {
                return false;
            }
            $value = get_object_vars($value);
        }
        foreach (is_array($value) ? $value : [] as $item) {
            if (!self::opaque($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The nodes `TreeReader::pushNodes()` finds in a field, each with its JSON depth; false near the depth limit or
     * where an object holds a string `type` without being a node.
     *
     * @param mixed $value
     * @param int $depth
     * @param array<array{\MarkupCarve\Carve\Node, int}> $found
     *
     * @return bool
     */
    private static function nodesIn(mixed $value, int $depth, array &$found): bool
    {
        if ($depth >= TreeReader::JSON_DEPTH - 1) {
            return false;
        }
        if ($value instanceof Node) {
            $found[] = [$value, $depth];

            return true;
        }
        if ($value instanceof stdClass) {
            if (isset($value->type) && is_string($value->type)) {
                return false;
            }
            $value = get_object_vars($value);
        }
        foreach (is_array($value) ? $value : [] as $item) {
            if ((is_array($item) || is_object($item)) && !self::nodesIn($item, $depth + 1, $found)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a value stays below the JSON depth limit.
     */
    private static function shallow(mixed $value, int $depth): bool
    {
        if (!is_array($value) && !is_object($value)) {
            return true;
        }
        if ($depth >= TreeReader::JSON_DEPTH - 1) {
            return false;
        }
        foreach ($value instanceof stdClass ? get_object_vars($value) : (array)$value as $item) {
            if (!self::shallow($item, $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The fields `TreeEncoder::node()` writes for a node without positions, with nested nodes left as nodes.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @throws \MarkupCarve\Carve\Json\Unmirrored
     *
     * @return array<string, mixed>
     */
    private function fieldsOf(Node $node): array
    {
        $id = spl_object_id($node);
        if (isset($this->fields[$id])) {
            return $this->fields[$id];
        }
        if ($node->type === 'abbreviation' && array_key_exists('expansion', $node->f)) {
            throw new Unmirrored();
        }
        $out = ['type' => self::plain($node->type)];
        foreach ($node->f as $key => $value) {
            if ($value === null || $value instanceof Attrs && $value->id === null && $value->classes === [] && $value->pairs === []) {
                continue;
            }
            if (isset(TreeEncoder::OMIT_EMPTY[$key]) && ($value === [] || $value instanceof stdClass && get_object_vars($value) === [])) {
                continue;
            }
            $out[$key !== '' && ctype_alpha($key[0]) && mb_check_encoding($key, 'UTF-8') ? $key : self::key($key)]
                = is_bool($value) || $value instanceof Node ? $value : self::plain($value);
        }
        if ($node->children !== null) {
            $children = self::plain($node->children);
            if ($this->copies !== [] && is_array($children)) {
                foreach ($children as $i => $child) {
                    if ($child instanceof Node && isset($this->copies[spl_object_id($child)])) {
                        $children[$i] = $this->copies[spl_object_id($child)];
                    }
                }
            }
            $out['children'] = $children;
        }
        // `TreeDecoder::position()` is null for a node with neither.
        if ($node->treePos !== '' || isset($node->layout['pos'])) {
            $pos = TreeDecoder::position($node);
            if ($pos !== null) {
                $out['pos'] = self::plain($pos);
            }
        }

        return $this->fields[$id] = $out;
    }

    /**
     * A value as `json_decode` reads its canonical JSON back, nodes kept as nodes.
     *
     * @throws \MarkupCarve\Carve\Json\Unmirrored
     */
    private static function plain(mixed $value): mixed
    {
        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new Unmirrored();
            }

            return $value;
        }
        if (is_int($value) && ($value > self::EXACT_INTEGER || $value < -self::EXACT_INTEGER)) {
            throw new Unmirrored();
        }
        if ($value === null || is_int($value) || is_bool($value) || $value instanceof Node) {
            return $value;
        }
        if ($value instanceof Attrs) {
            if ($value->id === null && $value->classes === [] && $value->pairs === []) {
                return [];
            }
            $out = new stdClass();
            if ($value->id !== null) {
                $out->id = self::plain($value->id);
            }
            if ($value->classes !== []) {
                $out->classes = self::plain($value->classes);
            }
            if ($value->pairs !== []) {
                $out->keyValues = self::plain($value->pairs);
            }

            return $out;
        }
        if (!is_array($value)) {
            throw new Unmirrored();
        }
        if (array_is_list($value)) {
            foreach ($value as $i => $item) {
                if (!$item instanceof Node) {
                    $value[$i] = self::plain($item);
                }
            }

            return $value;
        }
        $out = new stdClass();
        foreach ($value as $key => $item) {
            $out->{self::key($key)} = self::plain($item);
        }

        return $out;
    }

    /**
     * @throws \MarkupCarve\Carve\Json\Unmirrored
     */
    private static function key(string|int $key): string
    {
        $key = (string)$key;
        if ($key === '' || str_starts_with($key, "\0") || !mb_check_encoding($key, 'UTF-8')) {
            throw new Unmirrored();
        }

        return $key;
    }

    /**
     * The fields of a value the schema reads as an object.
     *
     * @return array<string, mixed>
     */
    private function objectFields(Node|stdClass $value): array
    {
        return $value instanceof Node ? $this->fieldsOf($value) : get_object_vars($value);
    }
}

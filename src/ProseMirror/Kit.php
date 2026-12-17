<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Import\Destinations;
use stdClass;

/**
 * The tables and helpers both bridge directions share: a port of carve-grammars `tiptap/tree.js`.
 *
 * Each ProseMirror node and mark keeps the tree fields the editor does not own in its `carve` attribute. `$`-prefixed
 * keys of `carve` are the kit's own bookkeeping; no tree field starts with `$`. An empty JSON object is a `stdClass`,
 * so it is written back as `{}`.
 *
 * @phpstan-type EditorAttributes array<string, mixed>
 * @phpstan-type EditorNode array<string, mixed>
 * @phpstan-type EditorNodes array<int, EditorNode>
 *
 * @internal
 */
final class Kit
{
    /**
     * @var array<string, array<string>>
     */
    private const OWNERS = [
        'astVersion' => ['document'],
        'srcByteLength' => ['document'],
        'extensions' => ['document'],
        'stages' => ['document'],
        'resources' => ['document'],
        'generatedId' => ['heading'],
        'role' => ['paragraph'],
        'level' => ['heading', 'section'],
        'marker' => ['list'],
        'spacing' => ['list'],
        'task' => ['list_item'],
        'kind' => ['admonition', 'directive'],
        'tocTarget' => ['directive'],
        'title' => ['admonition', 'directive', 'div', 'code_block'],
        'groupLabel' => ['admonition', 'directive', 'div', 'code_block'],
        'syntax' => ['code_block'],
        'format' => ['frontmatter', 'raw_block'],
        'form' => ['comment'],
        'key' => ['footnote', 'citation_definition', 'link_reference_definition', 'abbreviation_def'],
        'namespace' => ['footnote', 'citation_definition', 'link_reference_definition', 'abbreviation_def'],
        'name' => ['block_extension', 'leaf_extension', 'snippet_definition'],
        'version' => ['block_extension'],
        'fallback' => ['block_extension'],
        'props' => ['block_extension'],
        'slots' => ['block_extension'],
        'payload' => ['block_extension'],
        'resourceIds' => ['block_extension'],
        'source' => ['block_extension'],
        'caption' => ['block_quote', 'code_block', 'figure_group', 'include', 'paragraph', 'table'],
        'short' => ['caption'],
        'columns' => ['table'],
        'rowHeadColumns' => ['table_body'],
        'header' => ['table_cell'],
        'span' => ['table_cell'],
        'colspan' => ['table_cell'],
        'rowspan' => ['table_cell'],
        'align' => ['table_cell'],
        'valign' => ['table_cell'],
        'scope' => ['table_cell'],
        'headerIds' => ['table_cell'],
    ];

    /**
     * Inline containers that become marks: tree type => [mark name, the fields the mark owns].
     *
     * @var array<string, array{0: string, 1: array<string>}>
     */
    public const MARKS = [
        'strong' => ['bold', []],
        'emphasis' => ['italic', []],
        'underline' => ['underline', []],
        'strike' => ['strike', []],
        'highlight' => ['highlight', []],
        'subscript' => ['subscript', []],
        'superscript' => ['superscript', []],
        'insert' => ['carveInsert', []],
        'delete' => ['carveDelete', []],
        'small_caps' => ['carveSmallCaps', []],
        'span' => ['carveSpan', []],
        'link' => ['link', ['href']],
        'inline_footnote' => ['carveInlineFootnote', []],
        'inline_extension' => ['carveInlineExtension', []],
    ];

    /**
     * Block containers whose children are blocks.
     *
     * @var array<string, array{0: string, 1: array<string>}>
     */
    public const CONTAINERS = [
        'block_quote' => ['blockquote', []],
        'div' => ['carveDiv', []],
        'admonition' => ['carveAdmonition', ['kind']],
        'directive' => ['carveDirective', []],
        'section' => ['carveSection', []],
        'figure_group' => ['carveFigureGroup', []],
        'block_extension' => ['carveBlockExtension', []],
        'footnote' => ['carveFootnote', []],
        'definition_description' => ['carveDefinitionDescription', []],
        'caption' => ['carveCaption', []],
    ];

    /**
     * Textblocks whose children are inlines.
     *
     * @var array<string, array{0: string, 1: array<string>}>
     */
    public const TEXTBLOCKS = [
        'paragraph' => ['paragraph', []],
        'heading' => ['heading', ['level']],
        'definition_term' => ['carveDefinitionTerm', []],
        'line' => ['carveLine', []],
        'citation_definition' => ['carveCitationDefinition', []],
    ];

    /**
     * The paragraph of a figure that holds its image or display formula.
     *
     * @var string
     */
    public const MEDIA = 'carveMedia';

    /**
     * Blocks whose `value` is their editable text.
     *
     * @var array<string, string>
     */
    public const CODE_BLOCKS = [
        'comment' => 'carveComment',
        'raw_block' => 'carveRawBlock',
        'frontmatter' => 'carveFrontmatter',
    ];

    /**
     * Nodes whose title is edited as a leading `carveTitle` child.
     *
     * @var array<string, true>
     */
    public const TITLED = ['div' => true, 'admonition' => true, 'directive' => true];

    /**
     * @var array<string, true>
     */
    public const NEEDS_CONTENT = [
        'paragraph' => true,
        'heading' => true,
        'carveFootnote' => true,
        'carveDefinitionTerm' => true,
        'carveDefinitionDescription' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const DROPPED = ['type' => true, 'pos' => true, 'segments' => true, 'srcByteLength' => true];

    /**
     * @var array<string, true>
     */
    private const POSITIONS = ['pos' => true, 'segments' => true, 'srcByteLength' => true];

    /**
     * The host's `mapping` option, checked: `nodes` and `marks`, each ProseMirror name => typed entry.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{
     *     nodes: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     *     marks: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     * }
     */
    public static function mapping(mixed $mapping): array
    {
        if ($mapping !== null && !is_array($mapping)) {
            throw new CarveOptionError('mapping', 'expected nodes and marks maps of MappingEntry objects');
        }

        return (new MappingValidator($mapping))->entries();
    }

    /**
     * The Carve attributes of a declared node or mark: its class, and each declared attribute with a value as a
     * key/value pair (a string as it is, any other value as JSON).
     *
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param array<string, mixed> $attrs
     *
     * @return array{classes: array{string}, keyValues?: list<array{string, string}>}
     */
    public static function mappedAttrs(MappingEntry $entry, array $attrs): array
    {
        $keyValues = [];
        foreach ($entry->attributes ?? [] as $name) {
            $value = $attrs[$name] ?? null;
            if ($value !== null) {
                $keyValues[] = [
                    $name,
                    is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ];
            }
        }

        return $keyValues !== [] ? ['classes' => [$entry->class], 'keyValues' => $keyValues] : ['classes' => [$entry->class]];
    }

    /**
     * Whether a `div` or `span` with these fields is exactly what a declared entry saves, so loading it as the host type
     * loses nothing.
     *
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param array<string, mixed> $fields The node's fields without its type, children and positions.
     * @param bool $hasChildren
     * @param bool $atom
     */
    public static function declared(MappingEntry $entry, array $fields, bool $hasChildren, bool $atom): bool
    {
        if (array_diff_key($fields, ['attrs' => true]) !== [] || ($atom && $hasChildren)) {
            return false;
        }
        $attrs = self::map($fields['attrs'] ?? null);
        if (array_diff(array_keys($attrs), ['classes', 'keyValues']) !== [] || ($attrs['classes'] ?? null) !== [$entry->class]) {
            return false;
        }

        return self::declaredPairs($entry, $attrs['keyValues'] ?? []);
    }

    /**
     * Whether `$pairs` are key/value pairs of distinct keys the entry declares.
     *
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param mixed $pairs
     */
    private static function declaredPairs(MappingEntry $entry, mixed $pairs): bool
    {
        if (!is_array($pairs)) {
            return false;
        }
        $seen = [];
        foreach ($pairs as $pair) {
            $key = is_array($pair) ? ($pair[0] ?? null) : null;
            if (
                !is_string($key) || !is_string($pair[1] ?? null) || isset($seen[$key])
                || !in_array($key, $entry->attributes ?? [], true)
            ) {
                return false;
            }
            $seen[$key] = true;
        }

        return true;
    }

    /**
     * The ProseMirror attributes of a declared node: its key/value pairs.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, string>
     */
    public static function declaredAttrs(array $fields): array
    {
        $out = [];
        $pairs = self::map($fields['attrs'] ?? null)['keyValues'] ?? [];
        foreach (is_array($pairs) ? $pairs : [] as $pair) {
            if (is_array($pair) && is_string($pair[0] ?? null) && is_string($pair[1] ?? null)) {
                $out[$pair[0]] = $pair[1];
            }
        }

        return $out;
    }

    /**
     * `$tables` keyed by the second name: node or mark name => [tree type, owned fields].
     *
     * @param array<string, array{0: string, 1: array<string>}> $table
     *
     * @return array<string, array{0: string, 1: array<string>}>
     */
    public static function inverse(array $table): array
    {
        $out = [];
        foreach ($table as $tree => [$name, $owned]) {
            $out[$name] = [$tree, $owned];
        }

        return $out;
    }

    /**
     * The width of each row of `$rows` (`[colspan, rowspan]` per cell), row spans from above included.
     *
     * @param array<array<array{0: int, 1: int}>> $rows
     *
     * @return array<int>
     */
    public static function gridWidths(array $rows): array
    {
        $below = [];
        $out = [];
        foreach ($rows as $cells) {
            $taken = array_map(static fn (int $count): bool => $count > 0, $below);
            $column = 0;
            foreach ($cells as [$colspan, $rowspan]) {
                while ($taken[$column] ?? false) {
                    $column++;
                }
                for ($offset = 0; $offset < $colspan; $offset++) {
                    if ($rowspan > 1) {
                        $below[$column + $offset] = max($below[$column + $offset] ?? 0, $rowspan);
                    }
                    $taken[$column + $offset] = true;
                }
                $column += $colspan;
            }
            $out[] = max($column, $taken === [] ? 0 : max(array_keys($taken)) + 1);
            $below = array_map(static fn (int $count): int => max(0, $count - 1), $below);
        }

        return $out;
    }

    /**
     * A span count of an editor attribute: an integer above 1, or 1.
     */
    public static function spanCount(mixed $value): int
    {
        return is_int($value) && $value > 1 ? $value : 1;
    }

    /**
     * A copy of `$value` without positions, at any depth.
     */
    public static function clean(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::clean(...), $value);
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (isset(self::POSITIONS[$key])) {
                continue;
            }
            $out[$key] = self::clean($item);
        }

        return $out;
    }

    /**
     * The fields of `$node` other than its type, positions and the names in `$omit`.
     *
     * @param array<string, mixed> $node
     * @param array<string> $omit
     *
     * @return array<string, mixed>
     */
    public static function fields(array $node, array $omit = []): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (isset(self::DROPPED[$key]) || in_array($key, $omit, true)) {
                continue;
            }
            $out[$key] = self::clean($value);
        }

        return $out;
    }

    /**
     * `carve` as an attribute value: null when it holds nothing.
     *
     * @param array<string, mixed> $carve
     *
     * @return array<string, mixed>|null
     */
    public static function carveAttr(array $carve): ?array
    {
        return $carve !== [] ? $carve : null;
    }

    /**
     * C2-I-067: a destination holds no whitespace, so it is spelled as an import spells it (C2-M-050). A lone CR is no
     * line ending (C2-B-010): a parsed destination can hold one and keeps it. A reference keeps the address it
     * resolved to, as a heading id can hold a space.
     *
     * @param string $url
     * @param array<array-key, mixed> $node The link or image that holds it.
     */
    public static function destination(string $url, array $node): string
    {
        return isset($node['key']) || strpbrk($url, " \t\n") === false ? $url : Destinations::spelled($url);
    }

    /**
     * The tree fields of a `carve` attribute, without the kit's own keys.
     *
     * @return array<string, mixed>
     */
    public static function treeFields(mixed $carve, ?string $type = null): array
    {
        $out = [];
        if (!is_array($carve)) {
            return $out;
        }
        foreach ($carve as $key => $value) {
            if ($type !== null && isset(self::OWNERS[$key]) && !in_array($type, self::OWNERS[$key], true)) {
                continue;
            }
            $name = (string)$key;
            if (!str_starts_with($name, '$')) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $pm
     *
     * @return array<string, mixed>
     */
    public static function carveOf(array $pm): array
    {
        $attrs = $pm['attrs'] ?? null;
        if ($attrs instanceof stdClass) {
            $attrs = get_object_vars($attrs);
        }
        $carve = is_array($attrs) ? ($attrs['carve'] ?? null) : null;

        return self::map($carve);
    }

    /**
     * An object member of decoded JSON, or `[]`.
     *
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        if (!is_array($value)) {
            if (!$value instanceof stdClass) {
                return [];
            }
            $value = get_object_vars($value);
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string)$key] = $item;
        }

        return $out;
    }

    /**
     * The objects of a decoded JSON array, or `[]`.
     *
     * @return array<int, EditorNode>
     */
    public static function nodes(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $out[] = self::map($item);
            }
        }

        return $out;
    }

    public static function str(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string)$value : '';
    }

    /**
     * JSON objects as arrays, except that an empty object stays an object.
     */
    public static function decode(string $json): mixed
    {
        return self::arrays(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * The JSON of a bridge value, with the empty objects of the input still objects.
     *
     * @param array<string, mixed> $value
     * @param int $flags
     */
    public static function encode(array $value, int $flags = 0): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | $flags);
    }

    private static function arrays(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $members = get_object_vars($value);
            if ($members === []) {
                return $value;
            }

            return array_map(self::arrays(...), $members);
        }
        if (is_array($value)) {
            return array_map(self::arrays(...), $value);
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\HeapPages;
use ReflectionFunction;
use stdClass;
use function array_key_exists;
use function count;
use function is_array;
use function is_float;
use function is_object;
use function strlen;

/**
 * Internal engine type.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class TreeReader
{
    use TreeReaderChecks;

    /**
     * @var array<string, true>
     */
    private const DOCUMENT_TYPE = ['document' => true];

    /**
     * @var array<string, true>
     */
    private const FULL_READER_TYPES = ['abbreviation' => true, 'block_extension' => true, 'inline_extension' => true];

    /**
     * @var array<string, true>
     */
    private const TABLE_TYPE = ['table' => true];

    /**
     * @var array<string, true>
     */
    private const TABLE_GROUP_TYPES = ['table_head' => true, 'table_body' => true, 'table_foot' => true];

    /**
     * @var array<string, true>
     */
    private const TABLE_CELL_TYPE = ['table_cell' => true];

    /**
     * C2-A-171: three JSON levels per tree level at most (object, slot list, a wrapper such as `caption`), for the document and
     * every file of the longest include chain.
     *
     * @var int
     */
    public const JSON_DEPTH = 3 * (Tables::BLOCK_DEPTH + Tables::INLINE_DEPTH + 8) * (Tables::INCLUDE_DEPTH + 1);

    /**
     * C2-B-190: the containers that count one level each.
     *
     * @var array<string, true>
     */
    public const CONTAINERS = TreeDepth::CONTAINERS;

    /**
     * @var array<string, true> C2-A-124 with the common fields of C2-A-027.
     */
    private const UNQUALIFIED_FIELDS = [
        'type' => true,
        'name' => true,
        'children' => true,
        'attrs' => true,
        'data' => true,
        'pos' => true,
        'segments' => true,
        'metadata' => true,
        'dir' => true,
        'lang' => true,
    ];

    /**
     * C2-I-118: every inline node with children counts one level of its inline content.
     *
     * @var array<string, true>
     */
    public const INLINE = TreeDepth::INLINE;

    /**
     * The nodes whose `children` hold blocks (C2-A-221).
     *
     * @var array<string, true>
     */
    private const BLOCK_CHILDREN = [
        'document' => true,
        'include' => true,
        'admonition' => true,
        'block_extension' => true,
        'block_quote' => true,
        'caption' => true,
        'definition_description' => true,
        'directive' => true,
        'div' => true,
        'figure_group' => true,
        'footnote' => true,
        'list_item' => true,
        'section' => true,
        'table_cell' => true,
    ];

    /**
     * Node fields whose values are not walked for child nodes.
     *
     * @var array<string, true>
     */
    public const OPAQUE_FIELDS = TreeDepth::OPAQUE_FIELDS;

    private static ?stdClass $schema = null;

    /**
     * @param string $json
     * @param array<string, mixed> $options
     */
    public static function read(string $json, array $options = []): Node
    {
        $root = self::check($json, $options);
        $node = TreeDecoder::consume($root);
        $node->layout['jsonByteLength'] = strlen($json);

        return $node;
    }

    /**
     * `read()` into readonly nodes, with no engine tree in between.
     *
     * @param string $json
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Json\TreeDepth|null $expanded
     */
    public static function document(string $json, array $options = [], ?TreeDepth $expanded = null): Document
    {
        $root = self::check($json, $options, $expanded);
        // Expansions never add up to more bytes than the JSON holds, so a short text keeps them all.
        if (strlen($json) > DecodedExpansions::MIN_BUDGET) {
            (new DecodedExpansions())->limit($root);
            // The checked JSON leaves free pages that the readonly tree otherwise allocates again at the memory cap.
            HeapPages::release(4 * 1024 * 1024);
        }

        return TypedTree::document($root);
    }

    /**
     * Read an already decoded AST tree from an internal producer. The input is consumed as its JSON object shape is
     * assembled, then passed through the same schema and semantic checks as `document()`.
     *
     * @param-out array<array-key, DecodedValue> $tree
     *
     * @param array<string, DecodedValue> $tree
     * @param array<string, DecodedValue> $options
     */
    public function documentFromArray(array &$tree, array $options = []): Document
    {
        if (
            !is_string($tree['type'] ?? null) || !isset(self::DOCUMENT_TYPE[$tree['type']])
            || isset($tree['extensions']) || $options !== [] || TreeDepth::exceeds($tree)
            || !$this->validUtf8EncodedTree($tree)
        ) {
            return $this->documentViaJson($tree, $options);
        }
        $headers = new HeaderReferences();
        $annotationIds = [];
        $resourceReferences = 0;
        $needsIdentityCheck = false;
        $needsFullReader = false;
        $visit = function (
            stdClass $node,
            string $path,
        ) use (
            $headers,
            &$annotationIds,
            &$resourceReferences,
            &$needsIdentityCheck,
            &$needsFullReader,
        ): void {
            $type = is_string($node->type ?? null) ? $node->type : '';
            if ($this->checkSimpleNode($node, $type, $path)) {
                return;
            }
            $view = $this->nodeView($node);
            $needsFullReader = $needsFullReader || isset(self::FULL_READER_TYPES[$type]);
            self::checkNode($view, $path, []);
            self::checkBounds($view, $path, $resourceReferences);
            $headers->add($view, $path);
            self::checkAnnotationIds($view, $path, $annotationIds);
            $needsIdentityCheck = $needsIdentityCheck || isset($view->id);
        };
        try {
            $validator = new FastTreeValidator(self::schema());
            $valid = $validator->validArray($tree, $visit);
            $headers->check();
        } catch (CarveTreeError) {
            return $this->documentViaJson($tree, $options);
        }
        if (!$valid || $validator->hasUnsafeNumber() || $needsIdentityCheck || $needsFullReader) {
            return $this->documentViaJson($tree, $options);
        }

        return TypedTree::consumeArray($tree);
    }

    /**
     * These field sets have no metadata, IDs or extension data. The schema traversal already checked every field and
     * child type; run the applicable structural rule without creating another node view.
     *
     * @var array<string, int>
     */
    private const SIMPLE_FIELDS = [
        'document' => 3,
        'paragraph' => 2,
        'heading' => 3,
        'strong' => 2,
        'emphasis' => 2,
        'block_quote' => 2,
        'div' => 2,
        'list' => 4,
        'list_item' => 2,
        'table' => 3,
        'table_head' => 2,
        'table_body' => 2,
        'table_foot' => 2,
        'table_row' => 2,
        'table_cell' => 3,
        'table_column' => 1,
        'cell_paragraph' => 2,
    ];

    /**
     * @var array<string, true>
     */
    private const SIMPLE_SNIPPET_LISTS = [
        'document' => true,
        'paragraph' => true,
        'heading' => true,
        'strong' => true,
        'emphasis' => true,
        'block_quote' => true,
        'div' => true,
        'list_item' => true,
        'cell_paragraph' => true,
    ];

    private function checkSimpleNode(stdClass $node, string $type, string $path): bool
    {
        if (!isset(self::SIMPLE_FIELDS[$type]) || count(get_object_vars($node)) !== self::SIMPLE_FIELDS[$type]) {
            return false;
        }
        if (isset(self::SIMPLE_SNIPPET_LISTS[$type]) && is_array($node->children ?? null)) {
            self::useModes($node->children, $path . '/children', isset(self::BLOCK_CHILDREN[$type]));
        }
        if (isset(self::TABLE_TYPE[$type])) {
            self::groupOrder($node, $path);
        } elseif (isset(self::TABLE_GROUP_TYPES[$type])) {
            (new TableSpanCheck())->check($node, $path);
        } elseif (isset(self::TABLE_CELL_TYPE[$type])) {
            self::cellChildren($node, $path);
        }

        return true;
    }

    /**
     * The value objects a node's semantic checks inspect, in the reader's decoded-object form. Child lists stay as
     * arrays; the schema traversal calls this once for each child node.
     */
    private function nodeView(stdClass $node): stdClass
    {
        $view = clone $node;
        foreach (['attrs', 'data', 'props', 'metadata', 'options', 'source', 'slots', 'payload'] as $name) {
            if (is_array($view->{$name} ?? null)) {
                $view->{$name} = $this->valueView($view->{$name});
            }
        }

        return $view;
    }

    /**
     * @param array<array-key, DecodedValue> $value
     *
     * @return \stdClass|list<DecodedValue>
     */
    private function valueView(array $value): stdClass|array
    {
        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $out[] = is_array($item) ? $this->valueView($item) : $item;
            }

            return $out;
        }
        $out = new stdClass();
        foreach ($value as $key => $item) {
            $out->{$key} = is_array($item) ? $this->valueView($item) : $item;
        }

        return $out;
    }

    /**
     * JSON encoding rejects malformed UTF-8 even in unused data and object keys. Check those bytes before the
     * direct path consumes the tree, including values represented as decoded JSON objects.
     *
     * @param array<string, DecodedValue> $tree
     */
    private function validUtf8Tree(array $tree): bool
    {
        $pending = [$tree];
        while ($pending !== []) {
            $current = array_pop($pending);
            $fields = $current instanceof stdClass ? get_object_vars($current) : $current;
            foreach ($fields as $key => $value) {
                if (is_string($key) && !mb_check_encoding($key, 'UTF-8')) {
                    return false;
                }
                if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                    return false;
                }
                if (is_array($value) || $value instanceof stdClass) {
                    $pending[] = $value;
                }
            }
        }

        return true;
    }

    /**
     * PHP accepts recursive arrays here; PHPStan's mbstring stub only types arrays of scalar values. A decoded
     * JSON object makes mb_check_encoding return false, so scan its strings in that case.
     *
     * @param array<string, DecodedValue> $tree
     */
    private function validUtf8EncodedTree(array $tree): bool
    {
        return (new ReflectionFunction('mb_check_encoding'))->invoke($tree, 'UTF-8') === true
            || $this->validUtf8Tree($tree);
    }

    /**
     * The shared reader path for a producer shape needing JSON number spelling, object identity, or a full check.
     *
     * @param-out array<array-key, DecodedValue> $tree
     *
     * @param array<string, DecodedValue> $tree
     * @param array<string, DecodedValue> $options
     */
    private function documentViaJson(array &$tree, array $options): Document
    {
        $json = json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $tree = [];

        return self::document($json, $options);
    }

    /**
     * `read()` of the JSON of a tree with no source. The positions TreeDecoder packed skip the JSON and move to the
     * copy, so a large tree and its decoded JSON are not both held; any tree that does not pair up is read in full.
     *
     * @param \MarkupCarve\Carve\Node $tree
     * @param array<string, mixed> $options
     */
    public static function readNode(Node $tree, array $options = []): Node
    {
        if (!array_key_exists('annotations', $options)) {
            [$json, $length] = TreeEncoder::jsonWithoutPackedPositions($tree);
            if ($length !== strlen($json)) {
                $node = self::read($json, $options);
                unset($json);
                if (TreeDecoder::movePackedPositions($tree, $node)) {
                    $node->layout['jsonByteLength'] = $length;

                    return $node;
                }
                unset($node);
            }
        }

        return self::read(TreeEncoder::json($tree, null), $options);
    }

    /**
     * Whether a tree in array form is deeper than `read()` takes (C2-A-171), counted as `read()` counts, without
     * encoding or decoding it.
     *
     * @param array<string, mixed> $tree
     */
    public static function exceedsDepth(array $tree): bool
    {
        return TreeDepth::exceeds($tree);
    }

    /**
     * Runs every check of `read()` without building the tree.
     *
     * @param string $json
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Json\TreeDepth|null $expanded
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return \stdClass The checked document object, envelope declarations lifted into it.
     */
    public static function check(string $json, array $options = [], ?TreeDepth $expanded = null): stdClass
    {
        try {
            $value = json_decode($json, false, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new CarveTreeError(
                '',
                $e->getCode() === JSON_ERROR_DEPTH ? TreeErrorReason::TooDeep : TreeErrorReason::JsonSyntax,
                $e->getMessage(),
                $e,
            );
        }
        TreeNumbers::check($json);

        // Decoded JSON holds no invalid UTF-8, and TreeNumbers refused every number binary64 does not keep, so a tree
        // is built from it directly.
        return self::checked($value, $options, expanded: $expanded);
    }

    /**
     * `check(TreeEncoder::json($tree, null))` without the canonical spelling, which `json_decode` does not see: key order
     * and string escapes. A float (whose spelling can decide between an integer and a float), an object or invalid
     * UTF-8 takes the canonical path.
     *
     * @param \MarkupCarve\Carve\Node $tree
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Node|null $before
     */
    public static function checkTreeOf(Node $tree, array $options = [], ?Node $before = null): void
    {
        $encoded = (new TreeEncoder())->encode($tree, null);
        $plain = true;
        array_walk_recursive($encoded, static function (mixed $value) use (&$plain): void {
            if (is_float($value) || is_object($value)) {
                $plain = false;
            }
        });
        $json = $plain ? json_encode($encoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : false;
        unset($encoded);
        self::check($json === false ? TreeEncoder::json($tree, null) : $json, $options, $before === null ? null : new TreeDepth($before));
    }

    /**
     * @param mixed $decoded
     * @param array<string, mixed> $options
     * @param bool $fast
     * @param \MarkupCarve\Carve\Json\TreeDepth|null $expanded
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return \stdClass The document node.
     */
    private static function checked(mixed $decoded, array $options, bool $fast = true, ?TreeDepth $expanded = null): stdClass
    {
        self::checkSchema($decoded, $fast);
        [$root, $envelope] = self::checkedDocument($decoded);
        self::checkIdentityDeclarations($root, $envelope);
        $declared = self::declarations($root, $envelope, $options);
        $standardTabs = self::hasStandardTabs($declared, $options);
        $expanded ??= new TreeDepth();
        $requiredSlots = self::requiredSlots($options);
        if (self::checkTree($root, $declared, $envelope ? '/document' : '', $standardTabs, $requiredSlots, $expanded)) {
            self::checkNodeIds($root, $declared, $envelope ? '/document' : '');
        }
        if (!$expanded->retained()) {
            throw new CarveTreeError('', TreeErrorReason::TooDeep, 'depth');
        }
        if (array_key_exists('annotations', $options)) {
            AnnotationRangeCheck::check($root, $options['annotations'], $declared);
        }
        if ($envelope) {
            self::liftDeclarations($root, $envelope);
        }

        return $root;
    }

    /**
     * Locate the document node after its schema has been checked.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return array{\stdClass, \stdClass|null}
     */
    private static function checkedDocument(mixed $decoded): array
    {
        if (!$decoded instanceof stdClass) {
            throw new CarveTreeError('', TreeErrorReason::NotATree, 'not a tree');
        }
        $envelope = isset($decoded->document);
        $root = $envelope ? $decoded->document : $decoded;
        if (!$root instanceof stdClass) {
            throw new CarveTreeError('/document', TreeErrorReason::NotATree, 'the envelope holds no document');
        }
        if ($envelope && $decoded->astVersion !== $root->astVersion) {
            throw new CarveTreeError('/document/astVersion', TreeErrorReason::InvalidEnvelope, 'envelope-version');
        }

        return [$root, $envelope ? $decoded : null];
    }

    private static function checkSchema(mixed $decoded, bool $fast): void
    {
        $schema = self::schema();
        if ($fast && (new FastTreeValidator($schema))->valid($decoded)) {
            return;
        }
        $validator = new SchemaValidator($schema);
        if (!$validator->valid($decoded, $schema)) {
            $first = $validator->errors[0] ?? '$';
            if (!$decoded instanceof stdClass) {
                throw new CarveTreeError(self::schemaPointer($first), TreeErrorReason::NotATree, $first);
            }
            $failure = new SchemaFailure($decoded, $schema);
            $error = $failure->error($first);
            $pointer = self::schemaPointer($error);
            $extension = $failure->missingSlot($pointer, $error);
            if ($extension !== null) {
                throw new CarveTreeError($extension, TreeErrorReason::InvalidExtension, $error);
            }

            throw new CarveTreeError($pointer, $failure->reason($pointer, $error), $error);
        }
    }

    /**
     * C2-A-013 (carve#6888): the envelope declarations the root lacks go to the end of the root `extensions`, so the
     * decoded tree is valid without its envelope.
     *
     * @param \stdClass $root
     * @param \stdClass $envelope
     */
    private static function liftDeclarations(stdClass $root, stdClass $envelope): void
    {
        $own = [];
        foreach ($root->extensions ?? [] as $item) {
            $own[$item->name] = true;
        }
        $lifted = $root->extensions ?? [];
        foreach ($envelope->extensions ?? [] as $item) {
            if (!isset($own[$item->name])) {
                $lifted[] = $item;
            }
        }
        if (count($lifted) !== count($root->extensions ?? [])) {
            $root->extensions = $lifted;
        }
    }

    /**
     * C2-A-017: the root and envelope declarations of one name agree in version, required flag and ordered slots.
     *
     * @param \stdClass $one
     * @param \stdClass $other
     */
    private static function sameDeclaration(stdClass $one, stdClass $other): bool
    {
        return $one->version === $other->version && $one->required === $other->required && $one->slots === $other->slots;
    }

    /**
     * @param array<string, \stdClass> $declared
     * @param array<string, mixed> $options
     */
    private static function hasStandardTabs(array $declared, array $options): bool
    {
        if (isset($declared['carve.tabs'])) {
            return true;
        }
        $extensions = $options['extensions'] ?? [];
        foreach (is_array($extensions) ? $extensions : [] as $extension) {
            if ($extension === 'carve.tabs' || ($extension instanceof ExtensionDefinition && $extension->name === 'carve.tabs')) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-X-038: the required slots of each registered standard extension, with the least items of each.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, array<string, int>>
     */
    private static function requiredSlots(array $options): array
    {
        $extensions = $options['extensions'] ?? [];
        $required = [];
        foreach (is_array($extensions) ? $extensions : [] as $extension) {
            if ($extension instanceof ExtensionDefinition && $extension->version === '1') {
                // A host registration under a standard name answers for the slots it declares only.
                $required[$extension->name] = array_intersect_key(
                    Tables::EXTENSION_REQUIRED_SLOTS[$extension->name] ?? [],
                    array_flip($extension->slots),
                );
            }
        }

        return $required;
    }

    private static function checkIdentityDeclarations(stdClass $root, ?stdClass $envelope): void
    {
        foreach (['/document' => $root, '' => $envelope] as $prefix => $holder) {
            foreach ($holder->extensions ?? [] as $entry) {
                // C2-A-224: `carve.identity` is reserved in contract 3, whatever its version.
                $name = $entry->name;
                if (
                    $name === 'carve.identity'
                    || ($name === 'carve.range' && $entry->version === '1' && ($entry->required || $entry->slots !== []))
                ) {
                    throw new CarveTreeError(
                        ($envelope === null ? '' : $prefix) . '/extensions',
                        TreeErrorReason::InvalidExtension,
                        'extension-declaration',
                    );
                }
            }
        }
    }

    public static function schema(): stdClass
    {
        if (self::$schema === null) {
            $path = dirname(__DIR__, 2) . '/spec/data/ast-schema.json';
            $schema = json_decode((string)file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
            if (!$schema instanceof stdClass) {
                throw new CarveTreeError('', TreeErrorReason::InvalidValue, 'the AST schema is no object');
            }
            self::$schema = $schema;
        }

        return self::$schema;
    }

    private static function schemaPointer(string $error): string
    {
        $path = explode(': ', $error, 2)[0];
        $path = preg_replace_callback('/\[([0-9]+)\]|\.([^\.\[]+)/', static function (array $match): string {
            return '/' . str_replace(['~', '/'], ['~0', '~1'], $match[1] !== '' ? $match[1] : $match[2]);
        }, $path);

        return substr((string)$path, 1);
    }

    /**
     * @param \stdClass $root
     * @param \stdClass|null $envelope
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return array<string, \stdClass>
     */
    private static function declarations(stdClass $root, ?stdClass $envelope, array $options): array
    {
        $all = [];
        foreach (['root' => $root, 'envelope' => $envelope] as $place => $holder) {
            if ($holder === null) {
                continue;
            }
            $seen = [];
            foreach ($holder->extensions ?? [] as $i => $item) {
                $path = ($place === 'root' ? ($envelope === null ? '' : '/document') : '') . '/extensions/' . $i;
                if (isset($seen[$item->name])) {
                    throw new CarveTreeError($path . '/name', TreeErrorReason::InvalidExtension, 'duplicate-extension-declaration');
                }
                $seen[$item->name] = true;
                if (isset($all[$item->name]) && !self::sameDeclaration($all[$item->name], $item)) {
                    throw new CarveTreeError($path, TreeErrorReason::InvalidExtension, 'extension-declaration');
                }
                $all[$item->name] = $item;
                $implementations = $options['extensions'] ?? [];
                $implemented = is_array($implementations) ? ($implementations[$item->name] ?? null) : null;
                if ($item->required && $implemented !== $item->version) {
                    throw new CarveTreeError($path, TreeErrorReason::UnknownRequiredExtension, 'required-extension');
                }
            }
        }

        return $all;
    }
}

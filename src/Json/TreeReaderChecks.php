<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Merge\SemanticTree;
use stdClass;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * A cohesive part of the tree reader.
 *
 * @internal
 */
trait TreeReaderChecks
{
    /**
     * @param \stdClass $root
     * @param array<string, \stdClass> $declared
     * @param string $prefix
     * @param bool $standardTabs
     * @param array<string, array<string, int>> $requiredSlots
     * @param \MarkupCarve\Carve\Json\TreeDepth $depth
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return bool Whether a node carries an `id`.
     */
    private static function checkTree(
        stdClass $root,
        array $declared,
        string $prefix,
        bool $standardTabs,
        array $requiredSlots,
        TreeDepth $depth,
    ): bool {
        // The stack as parallel lists, with five counters per node: one small array per pending node held about
        // 300 bytes for each child of a long paragraph (carve-php#5722).
        $nodes = [$root];
        $paths = [$prefix];
        $counters = [0, 0, 0, 0, 0];
        $annotationIds = [];
        $acceptedTabs = [];
        $resourceReferences = 0;
        $headers = new HeaderReferences();
        $ids = false;
        while ($nodes !== []) {
            [$node, $path, $blocks, $inlines, $qualified, $unqualified, $inFallback] = self::popFrame($nodes, $paths, $counters);
            // A plain text node, the most common one, carries nothing these checks read; its depth is its parent's.
            if (($node->type ?? null) === NodeType::Text->value && count(get_object_vars($node)) === 2) {
                continue;
            }
            self::checkNode($node, $path, $declared);
            $ids = $ids || isset($node->id);
            self::checkBounds($node, $path, $resourceReferences);
            $headers->add($node, $path);
            self::checkAnnotationIds($node, $path, $annotationIds);
            $type = is_string($node->type ?? null) ? $node->type : '';
            if ($standardTabs) {
                self::checkStandardTabs($node, $path, $acceptedTabs);
            }
            if ($type === 'inline_extension' || $type === 'block_extension') {
                self::checkRequiredSlots($node, $path, $requiredSlots);
                if ($inFallback === 1) {
                    // C2-X-022: a fallback is core content.
                    throw new CarveTreeError($path, TreeErrorReason::InvalidExtension, 'fallback-holds-extension');
                }
                if (str_contains($node->name ?? '', '.')) {
                    $qualified++;
                    $unqualified = 0;
                } else {
                    $unqualified++;
                }
                if (!$depth->admitsExtension($qualified, $unqualified, $node)) {
                    throw new CarveTreeError($path, TreeErrorReason::TooDeep, 'extension-depth');
                }
            } else {
                $unqualified = 0;
            }
            if (isset(self::INLINE[$type])) {
                $inlines += (int)isset($node->children);
            } else {
                $inlines = 0;
                $blocks += (int)isset(self::CONTAINERS[$type]);
            }
            if ($blocks > Tables::BLOCK_DEPTH || !$depth->admits($inlines, $node)) {
                throw new CarveTreeError($path, TreeErrorReason::TooDeep, 'depth');
            }
            if ($type === 'include') {
                // C2-A-171: the children of an expanded include start again at level 0.
                $blocks = 0;
            }
            self::pushNodes($node, $path, [$blocks, $inlines, $qualified, $unqualified, $inFallback], $nodes, $paths, $counters);
        }
        $headers->check();

        return $ids;
    }

    /**
     * C2-A-132: bounds that accumulate across nodes or inspect an extension's opaque values.
     *
     * @param \stdClass $node
     * @param string $path
     * @param int $resourceReferences
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkBounds(stdClass $node, string $path, int &$resourceReferences): void
    {
        if (isset($node->metadata->fields)) {
            self::checkMetadata($node->metadata->fields, $path . '/metadata/fields');
        }
        if (isset($node->resourceIds)) {
            $resourceReferences += count($node->resourceIds);
            if ($resourceReferences > 4096) {
                throw new CarveTreeError($path, TreeErrorReason::ReaderCheck, 'more than 4096 resource references');
            }
        }
        $payloadBytes = 0;
        foreach ($node->payload ?? [] as $item) {
            $payload = $item->value;
            $payloadBytes += is_string($payload)
                ? strlen($payload)
                : strlen((string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            if ($payloadBytes > 8388608) {
                throw new CarveTreeError($path . '/payload', TreeErrorReason::InvalidExtension, 'extension-payload-bytes');
            }
        }
    }

    /**
     * C2-A-132 and C2-A-212: count nested metadata values, including each list or map member.
     *
     * @param \stdClass $fields
     * @param string $path
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkMetadata(stdClass $fields, string $path): void
    {
        $stack = [];
        foreach (get_object_vars($fields) as $name => $value) {
            $stack[] = [$value, $path . '/' . self::escape((string)$name), 1];
        }
        while ($stack !== []) {
            [$value, $valuePath, $depth] = array_pop($stack);
            if (!$value instanceof stdClass) {
                continue;
            }
            if ($depth > 64) {
                throw new CarveTreeError($valuePath, TreeErrorReason::TooDeep, 'metadata-depth');
            }
            if ($value->kind === 'list') {
                foreach ($value->value as $i => $child) {
                    $stack[] = [$child, $valuePath . '/value/' . $i, $depth + 1];
                }
            } elseif ($value->kind === 'map') {
                foreach (get_object_vars($value->value) as $name => $child) {
                    $stack[] = [$child, $valuePath . '/value/' . self::escape((string)$name), $depth + 1];
                }
            }
        }
    }

    /**
     * The last pending node of `checkTree()` with its path and counters. The lists move in step, so the fallbacks are
     * never taken.
     *
     * @param-out array<\stdClass> $nodes
     *
     * @param non-empty-array<\stdClass> $nodes
     * @param array<string> $paths
     * @param array<int> $counters
     *
     * @return array{\stdClass, string, int, int, int, int, int}
     */
    private static function popFrame(array &$nodes, array &$paths, array &$counters): array
    {
        $inFallback = array_pop($counters) ?? 0;
        $unqualified = array_pop($counters) ?? 0;
        $qualified = array_pop($counters) ?? 0;
        $inlines = array_pop($counters) ?? 0;

        $blocks = array_pop($counters) ?? 0;

        return [array_pop($nodes), array_pop($paths) ?? '', $blocks, $inlines, $qualified, $unqualified, $inFallback];
    }

    /**
     * @param \stdClass $node
     * @param string $path
     * @param array<int, true> $acceptedTabs
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkStandardTabs(stdClass $node, string $path, array &$acceptedTabs): void
    {
        if (($node->type ?? null) !== 'block_extension') {
            return;
        }
        if (($node->name ?? null) === 'carve.tabs') {
            foreach ($node->slots->tabs ?? [] as $at => $tab) {
                $tabPath = $path . '/slots/tabs/' . $at;
                if (
                    !$tab instanceof stdClass || ($tab->type ?? null) !== 'block_extension'
                    || ($tab->name ?? null) !== 'carve.tab' || !isset($tab->slots->body)
                ) {
                    throw new CarveTreeError($tabPath, TreeErrorReason::InvalidExtension, 'standard-tabs');
                }
                $acceptedTabs[spl_object_id($tab)] = true;
            }
        } elseif (($node->name ?? null) === 'carve.tab' && !isset($acceptedTabs[spl_object_id($node)])) {
            throw new CarveTreeError($path, TreeErrorReason::InvalidExtension, 'standard-tabs');
        }
    }

    /**
     * C2-X-038, C2-X-046: a missing slot is refused at the node, whether `slots` is absent or only lacks that slot.
     *
     * @param \stdClass $node
     * @param string $path
     * @param array<string, array<string, int>> $required The least items of each required slot, by extension name.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkRequiredSlots(stdClass $node, string $path, array $required): void
    {
        if (($node->version ?? null) !== '1') {
            // C2-X-004: another version is an unknown extension, which its fallback stands for.
            return;
        }
        foreach ($required[$node->name ?? ''] ?? [] as $slot => $least) {
            $items = $node->slots->{$slot} ?? null;
            if (!is_array($items)) {
                throw new CarveTreeError($path, TreeErrorReason::InvalidExtension, 'extension-slot-missing');
            }
            if (count($items) < $least) {
                throw new CarveTreeError($path . '/slots/' . $slot, TreeErrorReason::InvalidExtension, 'extension-slot-items');
            }
        }
    }

    /**
     * @param \stdClass $node
     * @param string $path
     * @param array<true> $seen
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkAnnotationIds(stdClass $node, string $path, array &$seen): void
    {
        foreach ($node->data->{'carve.annotation'}->ids ?? [] as $id) {
            if (isset($seen[$id])) {
                throw new CarveTreeError($path . '/data/carve.annotation', TreeErrorReason::InvalidAnnotations, 'annotation-id');
            }
            $seen[$id] = true;
        }
    }

    /**
     * C2-A-225: refuses the second node of one `id`, in structural slot order.
     *
     * @param \stdClass $root
     * @param array<string, \stdClass> $declared
     * @param string $prefix
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkNodeIds(stdClass $root, array $declared, string $prefix): void
    {
        $slots = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/node-slots.json'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($slots) || !is_array($slots['nodes'] ?? null)) {
            throw new CarveTreeError('', TreeErrorReason::ReaderCheck, 'identity-slots');
        }
        $seen = [];
        $pending = [[$root, $prefix]];
        while ($pending !== []) {
            [$node, $path] = array_pop($pending);
            $id = $node->id ?? null;
            if (is_string($id)) {
                if (isset($seen[$id])) {
                    throw new CarveTreeError($path . '/id', TreeErrorReason::ReaderCheck, 'identity-duplicate');
                }
                $seen[$id] = true;
            }
            $paths = $slots['nodes'][$node->type] ?? [];
            $names = is_array($paths) ? array_values(array_filter($paths, 'is_string')) : [];
            $children = self::identitySlots($node, $path, $declared, $names);
            for ($i = count($children) - 1; $i >= 0; $i--) {
                $pending[] = $children[$i];
            }
        }
    }

    /**
     * The child nodes in declared structural slot order.
     *
     * @param \stdClass $node
     * @param string $path
     * @param array<string, \stdClass> $declared
     * @param list<string> $paths
     *
     * @return list<array{\stdClass, string}>
     */
    private static function identitySlots(stdClass $node, string $path, array $declared, array $paths): array
    {
        $children = [];
        foreach ($paths as $slot) {
            if ($slot === 'slots.*') {
                foreach ($declared[$node->name ?? '']->slots ?? [] as $name) {
                    self::identityChildren($node->slots->{$name} ?? null, $path . '/slots/' . self::escape($name), $children);
                }

                continue;
            }
            self::identitySlotValues($node, explode('.', $slot), $path, $children);
        }

        return $children;
    }

    /**
     * Expand one structural slot path, including wildcard members.
     *
     * @param mixed $value
     * @param list<string> $parts
     * @param string $path
     * @param list<array{\stdClass, string}> $children
     */
    private static function identitySlotValues(mixed $value, array $parts, string $path, array &$children): void
    {
        if ($parts === []) {
            self::identityChildren($value, $path, $children);

            return;
        }
        $part = array_shift($parts);
        if ($part === '*') {
            $entries = $value instanceof stdClass ? get_object_vars($value) : (is_array($value) ? $value : []);
            if ($value instanceof stdClass) {
                uksort($entries, static fn (string|int $left, string|int $right): int => strcmp((string)$left, (string)$right));
            }
            foreach ($entries as $key => $child) {
                self::identitySlotValues($child, $parts, $path . '/' . self::escape((string)$key), $children);
            }

            return;
        }
        $next = $value instanceof stdClass ? ($value->{$part} ?? null) : null;
        self::identitySlotValues($next, $parts, $path . '/' . self::escape($part), $children);
    }

    /**
     * @param mixed $value
     * @param string $path
     * @param list<array{\stdClass, string}> $children
     */
    private static function identityChildren(mixed $value, string $path, array &$children): void
    {
        if ($value instanceof stdClass && isset($value->type)) {
            $children[] = [$value, $path];
        } elseif ($value instanceof stdClass) {
            $entries = get_object_vars($value);
            uksort($entries, static fn (string|int $left, string|int $right): int => strcmp((string)$left, (string)$right));
            foreach ($entries as $key => $child) {
                self::identityChildren($child, $path . '/' . self::escape((string)$key), $children);
            }
        } elseif (is_array($value)) {
            foreach ($value as $i => $child) {
                self::identityChildren($child, $path . '/' . $i, $children);
            }
        }
    }

    /**
     * @param \stdClass $node
     * @param string $path
     * @param array<string, \stdClass> $declared
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function checkNode(stdClass $node, string $path, array $declared): void
    {
        $seen = [];
        foreach ($node->attrs->keyValues ?? [] as $i => $pair) {
            $key = strtolower($pair[0]);
            if ($node->type === 'span' && $pair[0] === $key && in_array($key, ['abbr', 'time', 'kbd'], true)) {
                $key = 'semantic:' . $key;
            }
            if (isset($seen[$key])) {
                throw new CarveTreeError($path . '/attrs/keyValues/' . $i . '/0', TreeErrorReason::ReaderCheck, 'duplicate-attribute-key');
            }
            $seen[$key] = true;
        }
        foreach (isset($node->data) ? get_object_vars($node->data) : [] as $key => $value) {
            $keyPath = $path . '/data/' . self::escape($key);
            if (!isset($declared[$key])) {
                throw new CarveTreeError($keyPath, TreeErrorReason::ReaderCheck, 'data-undeclared');
            }
            self::opaque($value, $keyPath, 'data-holds-node');
        }
        if (isset($node->props)) {
            self::opaque($node->props, $path . '/props', 'props-holds-node');
        }
        self::typeChecks($node, $path, $declared);
    }

    /**
     * @param \stdClass $node
     * @param string $path
     * @param array<string, \stdClass> $declared
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function typeChecks(stdClass $node, string $path, array $declared): void
    {
        $type = $node->type ?? '';
        if ($type === 'include') {
            self::ranges($node, $path);
        } elseif ($type === 'table') {
            self::groupOrder($node, $path);
        } elseif (in_array($type, ['table_head', 'table_body', 'table_foot'], true)) {
            (new TableSpanCheck())->check($node, $path);
        } elseif ($type === 'autolink' && isset($node->text) && $node->text === ($node->href ?? null)) {
            // C2-A-058: a default has one encoding.
            throw new CarveTreeError($path . '/text', TreeErrorReason::ReaderCheck, 'autolink-default-text');
        } elseif ($type === 'smart_punctuation') {
            self::smartPunctuation($node, $path);
        } elseif ($type === 'table_cell') {
            self::cellChildren($node, $path);
        } elseif ($type === 'snippet_definition') {
            self::snippetDefinition($node, $path);
        }
        self::nodeListModes($node, $path, $type);
        if (in_array($node->type ?? '', ['block_extension', 'inline_extension'], true)) {
            self::extension($node, $path, $declared);
        }
    }

    /**
     * C2-A-220: a snippet definition holds no id, and its value is never empty.
     *
     * @param \stdClass $node
     * @param string $path
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function snippetDefinition(stdClass $node, string $path): void
    {
        if (isset($node->attrs) && $node->attrs instanceof stdClass && property_exists($node->attrs, 'id')) {
            throw new CarveTreeError($path . '/attrs/id', TreeErrorReason::ReaderCheck, 'snippet-definition-id');
        }
        if (isset($node->children) && $node->children === []) {
            throw new CarveTreeError($path . '/children', TreeErrorReason::ReaderCheck, 'snippet-definition-empty');
        }
    }

    /**
     * C2-A-221: the snippet uses of every node list of `$node`.
     *
     * @param \stdClass $node
     * @param string $path
     * @param string $type
     */
    private static function nodeListModes(stdClass $node, string $path, string $type): void
    {
        foreach (get_object_vars($node) as $key => $value) {
            if (is_array($value) && !isset(self::OPAQUE_FIELDS[$key])) {
                self::useModes($value, $path . '/' . self::escape($key), self::holdsBlocks($type, $key));
            }
        }
        // An inline extension's slots hold inline nodes; a block extension's slots follow its declaration.
        if ($type === 'inline_extension' && isset($node->slots) && $node->slots instanceof stdClass) {
            foreach (get_object_vars($node->slots) as $name => $slot) {
                if (is_array($slot)) {
                    self::useModes($slot, $path . '/slots/' . self::escape((string)$name), false);
                }
            }
        }
    }

    /**
     * Whether the list `$key` of a node of `$type` holds blocks; every other node list holds inline nodes.
     */
    private static function holdsBlocks(string $type, string $key): bool
    {
        return match ($key) {
            'children' => isset(self::BLOCK_CHILDREN[$type]),
            'longDescription' => true,
            'fallback' => $type === 'block_extension',
            default => false,
        };
    }

    /**
     * C2-A-221: the mode of a snippet use matches the list that holds it.
     *
     * @param array<mixed> $list
     * @param string $path
     * @param bool $blocks
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function useModes(array $list, string $path, bool $blocks): void
    {
        foreach ($list as $i => $child) {
            $mode = $child instanceof stdClass && ($child->type ?? null) === 'snippet_use' ? $child->mode ?? null
                : (is_array($child) && ($child['type'] ?? null) === 'snippet_use' ? $child['mode'] ?? null : false);
            if ($mode !== false && $mode !== ($blocks ? 'block' : 'inline')) {
                throw new CarveTreeError($path . '/' . $i . '/mode', TreeErrorReason::ReaderCheck, 'snippet-use-mode-mismatch');
            }
        }
    }

    /**
     * C2-A-098: the glyph and the source the table gives the kind.
     *
     * @param \stdClass $node
     * @param string $path
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function smartPunctuation(stdClass $node, string $path): void
    {
        $kind = $node->kind ?? '';
        if (isset($node->glyph) && $node->glyph !== self::glyphOf($kind)) {
            throw new CarveTreeError($path . '/glyph', TreeErrorReason::ReaderCheck, 'smart-punctuation-glyph');
        }
        if (is_string($kind) && is_string($node->source ?? null) && $node->source !== (Tables::SMART_SOURCES[$kind] ?? null)) {
            throw new CarveTreeError($path . '/source', TreeErrorReason::ReaderCheck, 'smart-punctuation-source');
        }
    }

    /**
     * C2-A-091: a cell has children, and a `cell_paragraph` is the only child of its cell; a span mark cell stays empty
     * (C2-A-092).
     *
     * @param \stdClass $node
     * @param string $path
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function cellChildren(stdClass $node, string $path): void
    {
        $children = is_array($node->children ?? null) ? $node->children : [];
        if ($children === [] && !isset($node->span)) {
            throw new CarveTreeError($path . '/children', TreeErrorReason::ReaderCheck, 'table-cell-children');
        }
        if (count($children) === 1) {
            return;
        }
        foreach ($children as $i => $child) {
            if (
                ($child instanceof stdClass && ($child->type ?? null) === 'cell_paragraph')
                || (is_array($child) && ($child['type'] ?? null) === 'cell_paragraph')
            ) {
                throw new CarveTreeError($path . '/children/' . $i, TreeErrorReason::ReaderCheck, 'table-cell-children');
            }
        }
    }

    /**
     * C2-A-086: at most one head, then the bodies, then at most one foot; comments come after them.
     *
     * @param \stdClass $node
     * @param string $path
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function groupOrder(stdClass $node, string $path): void
    {
        $rank = ['table_head' => 0, 'table_body' => 1, 'table_foot' => 2, 'comment' => 3];
        $last = -1;
        foreach ($node->children ?? [] as $i => $child) {
            $r = $rank[$child instanceof stdClass ? ($child->type ?? '') : (is_array($child) ? ($child['type'] ?? '') : '')] ?? 3;
            if ($r < $last || ($r === $last && $r !== 1 && $r !== 3)) {
                throw new CarveTreeError($path . '/children/' . $i, TreeErrorReason::ReaderCheck, 'table-group-order');
            }
            $last = $r;
        }
    }

    /**
     * C2-A-098: the glyph `data/smart-punctuation.json` gives a kind.
     *
     * @param mixed $kind
     *
     * @return string|null
     */
    private static function glyphOf(mixed $kind): ?string
    {
        if (!is_string($kind)) {
            return null;
        }
        if (isset(Tables::SMART_GLYPHS[$kind])) {
            return Tables::SMART_GLYPHS[$kind];
        }
        foreach (Tables::SMART_RUNS as [$runKind, $glyph]) {
            if ($runKind === $kind) {
                return $glyph;
            }
        }

        return null;
    }

    private static function ranges(stdClass $node, string $path): void
    {
        foreach (['lines', 'rows', 'cols'] as $key) {
            $range = $node->options->{$key} ?? null;
            if (!is_string($range)) {
                continue;
            }
            if (preg_match('/^([0-9]+)-([0-9]+)$/', $range, $m) && (int)$m[1] > (int)$m[2]) {
                throw new CarveTreeError($path . '/options/' . $key, TreeErrorReason::ReaderCheck, 'include-range');
            }
        }
    }

    /**
     * @param \stdClass $node
     * @param string $path
     * @param array<string, \stdClass> $declared
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function extension(stdClass $node, string $path, array $declared): void
    {
        $name = $node->name ?? '';
        if (!str_contains($name, '.')) {
            // C2-A-124: an unqualified inline extension carries `name`, `children` and the common fields only.
            foreach (get_object_vars($node) as $field => $value) {
                if (!isset(self::UNQUALIFIED_FIELDS[$field])) {
                    throw new CarveTreeError(
                        $path . '/' . self::escape($field),
                        TreeErrorReason::InvalidExtension,
                        'unqualified-extension-field',
                    );
                }
            }

            return;
        }
        if (isset($node->source)) {
            self::sourceName($node->source, $path . '/source/name');
        }
        if (!isset($declared[$name]) || $declared[$name]->version !== $node->version) {
            throw new CarveTreeError($path . '/name', TreeErrorReason::InvalidExtension, 'extension-declaration');
        }
        foreach (get_object_vars($node->slots ?? new stdClass()) as $slot => $value) {
            if (!in_array($slot, $declared[$name]->slots, true)) {
                throw new CarveTreeError($path . '/slots/' . self::escape($slot), TreeErrorReason::InvalidExtension, 'extension-slot');
            }
        }
    }

    /**
     * C2-X-025: a source name that a matcher of its form can claim.
     *
     * @param \stdClass $source
     * @param string $path
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private static function sourceName(stdClass $source, string $path): void
    {
        $name = is_string($source->name ?? null) ? $source->name : '';
        $form = $source->form ?? '';
        $claimed = match ($form) {
            // C2-B-127: the name of a plain div; `figure` is one only with a title or a label.
            'div' => self::whole($name, Tables::CHARS_DIV_NAME) && (!isset(Tables::DIV_NAME_KINDS[$name])
                || ($name === 'figure' && (isset($source->title) || isset($source->groupLabel)))),
            // A raw fence (`=name`) opens a raw block, not a code block.
            'fence' => self::whole($name, Tables::CHARS_LANGUAGE_WORD),
            'inline' => $name !== '' && strspn($name, Tables::SIGIL_INLINE_EXTENSION_FIRST, 0, 1) === 1
                && strspn($name, Tables::SIGIL_INLINE_EXTENSION_REST, 1) === strlen($name) - 1,
            default => true,
        };
        if (!$claimed) {
            throw new CarveTreeError($path, TreeErrorReason::InvalidExtension, 'extension-source-name');
        }
    }

    private static function whole(string $s, string $chars): bool
    {
        return $s !== '' && strspn($s, $chars) === strlen($s);
    }

    private static function opaque(mixed $value, string $path, string $reason): void
    {
        $stack = [[$value, $path]];
        while ($stack !== []) {
            [$value, $path] = array_pop($stack);
            if ($value instanceof stdClass) {
                if (isset($value->type) && is_string($value->type) && (new SemanticTree())->isNode($value->type)) {
                    throw new CarveTreeError($path, TreeErrorReason::ReaderCheck, $reason);
                }
                $value = get_object_vars($value);
            }
            if (is_array($value)) {
                foreach ($value as $key => $child) {
                    $stack[] = [$child, $path . '/' . self::escape((string)$key)];
                }
            }
        }
    }

    /**
     * @param \stdClass $node
     * @param string $path
     * @param array{int, int, int, int, int} $levels The block, inline, qualified and unqualified extension counts, and 1
     *   below a fallback.
     * @param array<\stdClass> $nodes
     * @param array<string> $paths
     * @param array<int> $counters
     */
    private static function pushNodes(
        stdClass $node,
        string $path,
        array $levels,
        array &$nodes,
        array &$paths,
        array &$counters,
    ): void {
        $inFallback = $levels[4];
        foreach (get_object_vars($node) as $key => $value) {
            if (isset(self::OPAQUE_FIELDS[$key]) || (!is_array($value) && !$value instanceof stdClass)) {
                continue;
            }
            $levels[4] = $key === 'fallback' ? 1 : $inFallback;
            $pending = [$value];
            $pendingPaths = [$path . '/' . self::escape($key)];
            while ($pending !== []) {
                $current = array_pop($pending);
                $currentPath = array_pop($pendingPaths) ?? '';
                if ($current instanceof stdClass) {
                    if (isset($current->type) && is_string($current->type)) {
                        $nodes[] = $current;
                        $paths[] = $currentPath;
                        array_push($counters, ...$levels);
                    } else {
                        foreach (get_object_vars($current) as $k => $v) {
                            if (is_array($v) || $v instanceof stdClass) {
                                $pending[] = $v;
                                $pendingPaths[] = $currentPath . '/' . self::escape((string)$k);
                            }
                        }
                    }
                } elseif (is_array($current)) {
                    foreach ($current as $k => $v) {
                        if (is_array($v) || $v instanceof stdClass) {
                            $pending[] = $v;
                            $pendingPaths[] = $currentPath . '/' . $k;
                        }
                    }
                }
            }
        }
    }

    private static function escape(string $part): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $part);
    }
}

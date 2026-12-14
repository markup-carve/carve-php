<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\CarveOptionError;

/**
 * A cohesive part of the ProseMirror to Carve converter.
 *
 * @phpstan-import-type CallbackTree from \MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve
 *
 * @internal
 */
trait ProseMirrorToCarveBlocks
{
    /**
     * @param array<string, mixed> $node
     * @param string $pointer
     *
     * @return array<string, mixed>
     */
    private function tag(array $node, string $pointer): array
    {
        if (!array_key_exists('$pointer', $node)) {
            $node['$pointer'] = $pointer;
        }

        return $node;
    }

    /**
     * @phpstan-param CallbackTree $pm
     *
     * @param array<string, mixed> $pm
     * @param string $path
     * @param bool $mark Whether `$pm` is a mark.
     */
    private function collectIgnored(array $pm, string $path, bool $mark = false): void
    {
        $type = Kit::str($pm['type'] ?? null);
        $attrs = Kit::map($pm['attrs'] ?? null);
        $read = null;
        foreach ($attrs as $attribute => $value) {
            if ($attribute === 'carve' || $value === null) {
                continue;
            }
            $read ??= $this->reads($type, $attrs, $mark);
            if (in_array($attribute, $read, true)) {
                continue;
            }
            if ((self::STOCK[$type][$attribute] ?? null) === $value) {
                continue;
            }
            $this->ignored[] = new IgnoredAttribute($path, $type, (string)$attribute, new JsonValue(
                json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ));
        }
        // A `^` below a cell of more than one column joins nothing (C2-B-172), so such a cell keeps only its columns.
        if (
            in_array($type, ['tableCell', 'tableHeader'], true)
            && Kit::spanCount($attrs['colspan'] ?? null) > 1 && Kit::spanCount($attrs['rowspan'] ?? null) > 1
        ) {
            $this->ignored[] = new IgnoredAttribute($path, $type, 'rowspan', new JsonValue(
                json_encode($attrs['rowspan'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ));
        }
        $this->ignoredChildren($pm, 'marks', $path, true);
        $this->ignoredChildren($pm, 'content', $path);
    }

    /**
     * Visit editor children without copying every node merely to inspect its attributes.
     * The index still counts only object children, as Kit::nodes does.
     *
     * @phpstan-param CallbackTree $pm
     * @phpstan-param 'marks'|'content' $key
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $pm
     * @param string $key
     * @param string $path
     * @param bool $mark
     */
    private function ignoredChildren(array $pm, string $key, string $path, bool $mark = false): void
    {
        $children = $pm[$key] ?? null;
        if (!is_array($children) || !array_is_list($children)) {
            return;
        }
        $index = 0;
        foreach ($children as $child) {
            if (!is_array($child)) {
                continue;
            }
            $this->collectIgnored($child, $path . '/' . $key . '/' . $index, $mark);
            $index++;
        }
    }

    /**
     * The attributes a node or mark reads: a declared mapping its own, a callback all of them.
     *
     * @param string $type
     * @param array<string, mixed> $attrs
     * @param bool $mark
     *
     * @return array<string>
     */
    private function reads(string $type, array $attrs, bool $mark): array
    {
        $host = $this->mapping[$mark ? 'marks' : 'nodes'][$type] ?? null;
        if ($host !== null) {
            return $host->attributes ?? array_values(array_diff(array_keys($attrs), $host->ignoredAttributes));
        }
        $read = self::READ[$type] ?? [];

        return isset(self::NAMED[$type]) ? [...$read, ...$this->named->carried($attrs, ...self::NAMED[$type])] : $read;
    }

    /**
     * @param array<string, mixed> $pm
     *
     * @return array<array<string, mixed>>
     */
    private static function content(array $pm): array
    {
        return Kit::nodes($pm['content'] ?? null);
    }

    /**
     * An empty paragraph with nothing carried is editor state (a placeholder, a fresh line), not content.
     *
     * @param array<string, mixed> $pm
     */
    private function isPlaceholder(array $pm): bool
    {
        if (($pm['type'] ?? null) !== 'paragraph' || self::content($pm) !== []) {
            return false;
        }

        return array_diff(array_keys(Kit::carveOf($pm)), ['$index']) === [];
    }

    /**
     * `$content` is the content of the node at `$base`, from index `$offset` on.
     *
     * @param array<array<string, mixed>> $content
     * @param string $base
     * @param int $offset
     *
     * @return array<array<string, mixed>>
     */
    private function blocks(array $content, string $base, int $offset = 0): array
    {
        $out = [];
        foreach (array_values($content) as $index => $pm) {
            if ($this->isPlaceholder($pm)) {
                continue;
            }
            $node = $this->block($pm, $base . '/content/' . ($index + $offset));
            if ($node !== null) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function with(array $node, array $fields): array
    {
        foreach ($fields as $key => $value) {
            $node[$key] = $value;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @return array<string, mixed>|null
     */
    private function block(array $pm, string $pointer): ?array
    {
        unset($this->mappedBlocks[$pointer]);
        $host = $this->mapping['nodes'][Kit::str($pm['type'] ?? null)] ?? null;
        $node = $host !== null ? $this->saveMapped($pm, $host, 'block', $pointer) : $this->blockOf($pm, $pointer);

        if ($node !== null && !array_key_exists('$pointer', $node)) {
            $node['$pointer'] = $pointer;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>|null
     */
    private function blockOf(array $pm, string $pointer): ?array
    {
        $type = Kit::str($pm['type'] ?? null);
        if (isset($this->textblocks()[$type])) {
            return $this->textblock($pm, $pointer);
        }
        if (isset($this->containers()[$type])) {
            return $this->container($pm, $pointer);
        }
        $code = array_search($type, Kit::CODE_BLOCKS, true);
        if ($code !== false) {
            return $this->with(['type' => $code], Kit::treeFields(Kit::carveOf($pm))) + ['value' => $this->textOf($pm)];
        }

        return match ($type) {
            'carveCaptioned' => $this->captioned($pm, $pointer),
            'carveBlock' => Kit::map(Kit::clean(array_diff_key(Kit::carveOf($pm), ['$index' => true]))),
            'codeBlock' => $this->codeBlock($pm),
            'horizontalRule' => $this->with(['type' => 'thematic_break'], Kit::treeFields(Kit::carveOf($pm))),
            'bulletList', 'orderedList', 'taskList' => $this->listNode($pm, $pointer),
            'carveDefinitionList' => $this->mixed($pm, 'definition_list', $pointer),
            'carveLineBlock' => $this->mixed($pm, 'line_block', $pointer),
            'table' => $this->table($pm, $pointer),
            // A block image, as Tiptap's Image extension makes by default, is an image paragraph (C2-A-136, C2-H-020).
            'image' => ['type' => 'paragraph', 'role' => 'image', 'children' => [$this->tag($this->image($pm), $pointer)]],
            default => throw new CarveOptionError(
                'doc',
                sprintf('ProseMirrorToCarve: no Carve node for the ProseMirror node "%s"', $type),
            ),
        };
    }

    /**
     * The tree node of a host node.
     *
     * @param array<string, mixed> $pm
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param string $position `block` or `inline`
     * @param string $pointer
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>
     */
    private function saveMapped(array $pm, MappingEntry $entry, string $position, string $pointer): array
    {
        $type = Kit::str($pm['type'] ?? null);
        $content = self::content($pm);
        if ($entry->as === null) {
            [$node, $call] = $this->mappedCallbackNode($pm, $entry, $position, $pointer);

            if (($this->helperCalls[$node] ?? null) !== $call) {
                $this->json->forget($node);
            }
            $encoded = $this->json->node($node);
            $this->restoreCallbackPointers($node, $encoded);
            if ($position === 'block' && $node instanceof BlockContent) {
                $this->mappedBlocks[$pointer] = $node;
            }

            return Kit::map($encoded);
        }
        $want = $position === 'block' ? Placement::Block : Placement::Inline;
        if ($entry->as !== $want) {
            throw new CarveOptionError('mapping', sprintf(
                'ProseMirrorToCarve: the ProseMirror node "%s" is mapped to a %s and cannot stand as %s',
                $type,
                $entry->as->value,
                $position === 'block' ? 'a block' : 'an inline',
            ));
        }
        if (!$entry->content && $content !== []) {
            throw new CarveOptionError(
                'mapping',
                sprintf('ProseMirrorToCarve: the ProseMirror node "%s" has content; map it with content: true', $type),
            );
        }

        return [
            'type' => $want->value,
            'attrs' => $this->mappedAttrs($entry, Kit::map($pm['attrs'] ?? null)),
            'children' => $position === 'block' ? $this->blocks($content, $pointer) : $this->inlines($content, $pointer),
        ];
    }

    /**
     * Run a custom mapping with typed child helpers and a call identity for its origins.
     *
     * @phpstan-param CallbackTree $pm
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $pm
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param string $position
     * @param string $pointer
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{\MarkupCarve\Carve\Ast\Node, int}
     */
    private function mappedCallbackNode(array $pm, MappingEntry $entry, string $position, string $pointer): array
    {
        $type = Kit::str($pm['type'] ?? null);
        $toTree = $entry->toTree;
        if ($toTree === null) {
            throw new CarveOptionError('mapping', sprintf(
                'ProseMirrorToCarve: the mapping of the ProseMirror node "%s" has no toTree',
                $type,
            ));
        }
        $previous = $this->activeMappingCall;
        $call = ++$this->nextMappingCall;
        $this->activeMappingCall = $call;
        try {
            $node = $toTree($pm, [
                'position' => $position,
                'blocks' => fn (array $content): array => $this->typedBlocks($content, $pointer),
                'inlines' => fn (array $content): array => $this->typedInlines($content, $pointer),
            ]);
        } finally {
            $this->activeMappingCall = $previous;
        }
        if (!$node instanceof Node || ($position === 'block' ? !$node instanceof BlockContent : !$node instanceof InlineContent)) {
            throw new CarveOptionError('mapping', sprintf('toTree for "%s" must return a typed %s node, not an array', $type, $position));
        }

        return [$node, $call];
    }

    /**
     * @return array<string, array{0: string, 1: array<string>}>
     */
    private function textblocks(): array
    {
        return $this->textblocks ??= Kit::inverse(Kit::TEXTBLOCKS);
    }

    /**
     * @return array<string, array{0: string, 1: array<string>}>
     */
    private function containers(): array
    {
        return $this->containers ??= Kit::inverse(Kit::CONTAINERS);
    }

    /**
     * Definition lists and line blocks: their children are their own node types and comments.
     *
     * @param array<string, mixed> $pm
     * @param string $type
     * @param string $pointer
     *
     * @return array<string, mixed>
     */
    private function mixed(array $pm, string $type, string $pointer): array
    {
        $node = $this->with(['type' => $type], Kit::treeFields(Kit::carveOf($pm)));

        return $node + ['children' => $this->blocks(self::content($pm), $pointer)];
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @return array<string, mixed>|null
     */
    private function captioned(array $pm, string $pointer): ?array
    {
        $content = self::content($pm);
        $node = isset($content[0]) ? $this->block($content[0], $pointer . '/content/0') : null;
        $caption = $content[1] ?? null;
        // An empty caption the editor made (to fill the wrapper) is no caption.
        $empty = $caption === null || (Kit::carveOf($caption)['$empty'] ?? null) !== true && !$this->filled($caption);
        if ($node !== null && $caption !== null && !$empty) {
            $node['caption'] = $this->block($caption, $pointer . '/content/1');
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $pm
     *
     * @return array<string, mixed>
     */
    private function codeBlock(array $pm): array
    {
        $carve = Kit::carveOf($pm);
        $node = $this->with(['type' => 'code_block'], Kit::treeFields($carve));
        $text = $this->textOf($pm);
        $node['value'] = $text . ((($carve['$newline'] ?? null) === false || str_ends_with($text, "\n")) ? '' : "\n");
        $language = Kit::map($pm['attrs'] ?? null)['language'] ?? null;
        if (is_string($language) && $language !== '') {
            $node['syntax'] = $language;
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $pm
     */
    private function textOf(array $pm): string
    {
        $text = '';
        foreach (self::content($pm) as $child) {
            $text .= Kit::str($child['text'] ?? null);
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @return array<string, mixed>
     */
    private function textblock(array $pm, string $pointer): array
    {
        [$tree, $owned] = $this->textblocks()[Kit::str($pm['type'] ?? null)];
        $carve = Kit::carveOf($pm);
        $node = $this->with(['type' => $carve['$type'] ?? $tree], Kit::treeFields($carve));
        $attrs = Kit::map($pm['attrs'] ?? null);
        foreach ($owned as $key) {
            if (isset($attrs[$key])) {
                $node[$key] = $attrs[$key];
            }
        }
        $node['children'] = $this->inlines(self::content($pm), $pointer);

        return $node;
    }

    /**
     * A paragraph that holds one image or one display math, and no other node but blank text, reads as an image or
     * math paragraph. The editor edits the content, so the role follows it.
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function withRole(array $node): array
    {
        unset($node['role']);
        $kept = [];
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            $type = is_array($child) ? ($child['type'] ?? '') : '';
            $value = is_array($child) ? ($child['value'] ?? null) : null;
            $blank = $type === 'text' && is_string($value) && trim($value, " \t") === '';
            if (!$blank) {
                $kept[] = $child;
            }
        }
        $only = $this->roleTarget($kept);
        $type = $only['type'] ?? null;
        if ($type === 'image' || ($type === 'math' && ($only['display'] ?? false) === true)) {
            // The role paragraph's source cannot hold the blank text beside its one image or math.
            $node = ['type' => 'paragraph', 'role' => $type] + $node;
            $node['children'] = $kept;
        }

        return $node;
    }

    /**
     * A role target may be followed only by transparent comment lines.
     *
     * @param array<mixed> $children
     *
     * @return array<mixed>
     */
    private function roleTarget(array $children): array
    {
        $first = is_array($children[0] ?? null) ? $children[0] : [];
        $break = false;
        foreach (array_slice($children, 1) as $follower) {
            $type = is_array($follower) ? ($follower['type'] ?? null) : null;
            if ($type === 'soft_break' && !$break) {
                $break = true;
            } elseif ($type === 'comment' && $break) {
                $break = false;
            } else {
                return [];
            }
        }

        return $break ? [] : $first;
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @return array<string, mixed>
     */
    private function container(array $pm, string $pointer): array
    {
        [$tree, $owned] = $this->containers()[Kit::str($pm['type'] ?? null)];
        $node = $this->with(['type' => $tree], Kit::treeFields(Kit::carveOf($pm)));
        $attrs = Kit::map($pm['attrs'] ?? null);
        foreach ($owned as $key) {
            if (isset($attrs[$key])) {
                $node[$key] = $attrs[$key];
            }
        }
        $content = self::content($pm);
        $offset = 0;
        if (($content[0]['type'] ?? null) === 'carveTitle') {
            $title = $this->inlines(self::content($content[0]), $pointer . '/content/0');
            if ($title !== []) {
                $node['title'] = $title;
            }
            $content = array_slice($content, 1);
            $offset = 1;
        }
        $node['children'] = $this->blocks($content, $pointer, $offset);

        return $node;
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultMarker(string $type): array
    {
        return $type === 'orderedList' ? ['kind' => 'ordered', 'style' => '1', 'delimiter' => '.'] : ['kind' => 'bullet', 'char' => '-'];
    }

    private function taskChecked(mixed $task): bool
    {
        $mark = is_array($task) ? ($task['mark'] ?? null) : null;

        return $mark === 'x' || $mark === 'X';
    }

    /**
     * Whether `$pm` holds anything but placeholders.
     *
     * @param array<string, mixed> $pm
     */
    private function filled(array $pm): bool
    {
        return array_filter(self::content($pm), fn (array $c): bool => !$this->isPlaceholder($c)) !== [];
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @return array<string, mixed>|null
     */
    private function listNode(array $pm, string $pointer): ?array
    {
        $fields = Kit::treeFields(Kit::carveOf($pm));
        // An item with nothing in it is what Enter or a toggle leaves behind, unless it was loaded empty.
        $items = array_filter(
            self::content($pm),
            fn (array $item): bool => (Kit::carveOf($item)['$empty'] ?? null) === true || $this->filled($item),
        );
        if ($items === []) {
            return null;
        }
        $node = $this->with(['type' => 'list', 'spacing' => 'tight'], $fields);
        $node['marker'] = $this->marker($pm, $fields['marker'] ?? null);
        $children = [];
        foreach ($items as $at => $item) {
            $children[] = $this->tag($this->listItem($item, $pointer . '/content/' . $at), $pointer . '/content/' . $at);
        }
        $node['children'] = $children;

        return $node;
    }

    /**
     * @param array<string, mixed> $pm
     * @param mixed $marker
     *
     * @return array<string, mixed>
     */
    private function marker(array $pm, mixed $marker): array
    {
        $type = Kit::str($pm['type'] ?? null);
        $wanted = match ($type) {
            'orderedList' => 'ordered',
            'bulletList' => 'bullet',
            default => null,
        };
        $marker = Kit::map($marker);
        if ($marker === [] || ($wanted !== null && ($marker['kind'] ?? null) !== $wanted)) {
            $marker = $this->defaultMarker($type);
        }
        $start = Kit::map($pm['attrs'] ?? null)['start'] ?? null;
        if ($type === 'orderedList' && is_int($start) && $start !== ($marker['start'] ?? 1)) {
            $marker['start'] = $start;
        }

        return $marker;
    }

    /**
     * @param array<string, mixed> $item
     * @param string $pointer
     *
     * @return array<string, mixed>
     */
    private function listItem(array $item, string $pointer): array
    {
        $itemFields = Kit::treeFields(Kit::carveOf($item));
        $child = $this->with(['type' => 'list_item'], $itemFields);
        if (($item['type'] ?? null) === 'taskItem') {
            $checked = (Kit::map($item['attrs'] ?? null)['checked'] ?? null) === true;
            if (!array_key_exists('task', $itemFields) || $this->taskChecked($itemFields['task']) !== $checked) {
                $child['task'] = ['mark' => $checked ? 'x' : ' '];
            }
        }
        $child['children'] = $this->blocks(self::content($item), $pointer);

        return $child;
    }

    /**
     * @template TValue
     *
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param array<string, TValue> $attrs
     *
     * @return list<array{string, string}>
     */
    private function mappedPairs(MappingEntry $entry, array $attrs): array
    {
        $pairs = [];
        foreach ($entry->attributes ?? [] as $name) {
            $value = $attrs[$name] ?? null;
            if ($value !== null) {
                $pairs[] = [
                    $name,
                    is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ];
            }
        }

        return $pairs;
    }

    /**
     * @template TValue
     *
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param array<string, TValue> $attrs
     *
     * @return array{classes: list<string>, keyValues?: list<array{string, string}>}
     */
    private function mappedAttrs(MappingEntry $entry, array $attrs): array
    {
        $pairs = $this->mappedPairs($entry, $attrs);

        return $pairs === [] ? ['classes' => [$entry->class]] : ['classes' => [$entry->class], 'keyValues' => $pairs];
    }
}

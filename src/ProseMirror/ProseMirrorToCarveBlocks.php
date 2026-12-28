<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\DeferredDefinitions;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Json\DeepJson;

/**
 * A cohesive part of the ProseMirror to Carve converter.
 *
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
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
                json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, DeepJson::DEPTH),
            ));
        }
        // A `^` below a cell of more than one column joins nothing (C2-B-172), so such a cell keeps only its columns.
        if (
            in_array($type, ['tableCell', 'tableHeader'], true)
            && Kit::spanCount($attrs['colspan'] ?? null) > 1 && Kit::spanCount($attrs['rowspan'] ?? null) > 1
        ) {
            $this->ignored[] = new IgnoredAttribute($path, $type, 'rowspan', new JsonValue(
                json_encode($attrs['rowspan'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, DeepJson::DEPTH),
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
        if (in_array($type, Kit::CODE_BLOCKS, true)) {
            return is_string($attrs['value'] ?? null) ? ['value'] : [];
        }
        $read = self::READ[$type] ?? [];

        return isset(self::NAMED[$type]) ? [...$read, ...$this->named->carried($attrs, ...self::NAMED[$type])] : $read;
    }

    /**
     * @param array<array-key, mixed> $pm
     *
     * @return array<int, EditorNode>
     */
    private function content(array $pm): array
    {
        return Kit::nodes($pm['content'] ?? null);
    }

    /**
     * @phpstan-param EditorNode $pm
     *
     * @param array<string, array|bool|float|int|string|null|object> $pm
     */
    private function originIndex(array $pm): ?int
    {
        $index = Kit::carveOf($pm)['$index'] ?? null;

        return is_int($index) ? $index : null;
    }

    /**
     * An empty paragraph with nothing carried is editor state (a placeholder, a fresh line), not content.
     *
     * @param array<string, mixed> $pm
     */
    private function isPlaceholder(array $pm): bool
    {
        if (($pm['type'] ?? null) !== 'paragraph' || $this->content($pm) !== []) {
            return false;
        }

        return array_diff(array_keys(Kit::carveOf($pm)), ['$index', '$literalCr']) === [];
    }

    /**
     * `$content` is the content of the node at `$base`, from index `$offset` on.
     *
     * @param array<int, EditorNode> $content
     * @param string $base
     * @param int $offset
     * @param bool $helper
     *
     * @return array<int, EditorNode>
     */
    private function blocks(array $content, string $base, int $offset = 0, bool $helper = false): array
    {
        $out = [];
        foreach (array_values($content) as $index => $pm) {
            $held = $this->documentBlocks->count();
            foreach ($this->blockRun($pm, $base . '/content/' . ($index + $offset)) as $node) {
                if (!$this->documentBlocks->nested($node, $this->originIndex($pm))) {
                    $out[] = $node;
                }
            }
            if ($helper) {
                $this->documentBlocks->appendDefinitions($held, $out);
            }
        }

        return $this->comments->free($out);
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     * @param bool $keepEmpty
     *
     * @return array<int, EditorNode>
     */
    private function blockRun(array $pm, string $pointer, bool $keepEmpty = false): array
    {
        $type = Kit::str($pm['type'] ?? null);
        $host = isset($this->mapping['nodes'][$type]);
        if (!$host && !$keepEmpty && $this->leftEmpty($pm)) {
            return [];
        }
        $held = $this->documentBlocks->count();
        $node = $this->block($pm, $pointer);
        if ($node === null) {
            return [];
        }
        $carve = Kit::carveOf($pm);
        $loose = ($carve['$loose'] ?? false) === true;
        if (!$host && $type === 'carveDefinitionList' && !$loose) {
            $entries = new DefinitionEntries($node);
            foreach ($this->content($pm) as $at => $child) {
                $entries->add(Kit::str($child['type'] ?? null), $this->blocks([$child], $pointer, $at)[0] ?? null);
            }

            return $entries->finish();
        }
        if (($node['children'] ?? null) === [] && ($node['fallback'] ?? []) === []) {
            if ($this->documentBlocks->count() > $held && !isset($node['title']) && !isset($node['caption'])) {
                return [];
            }
            if (!$host && !$keepEmpty && !$loose && ($carve['$empty'] ?? false) !== true && isset(Kit::NEEDS_CONTENT[$type])) {
                return [];
            }
        }

        return [$node];
    }

    /**
     * @param array<string, mixed> $pm
     */
    private function leftEmpty(array $pm): bool
    {
        $carve = Kit::carveOf($pm);
        $type = Kit::str($pm['type'] ?? null);
        if (($carve['$loose'] ?? false) === true || isset($this->mapping['nodes'][$type])) {
            return false;
        }
        if ($type === 'text') {
            return trim(Kit::str($pm['text'] ?? null), " \t") === '' && empty($pm['marks']);
        }

        return isset(Kit::NEEDS_CONTENT[$type]) && ($carve['$empty'] ?? false) !== true && !$this->hasContent($pm);
    }

    /**
     * @param array<string, mixed> $pm
     */
    private function hasContent(array $pm): bool
    {
        foreach ($this->content($pm) as $child) {
            if (!$this->leftEmpty($child)) {
                return true;
            }
        }

        return false;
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

        if ($host === null && ($node['type'] ?? null) === 'include') {
            $this->documentBlocks->place($node, $pointer);
        }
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
            return $this->comments->codeLike($pm, $code, $this->textOf($pm, preferValue: true));
        }

        return match ($type) {
            'image' => $this->blockImage($pm, $pointer),
            'carveCaptioned' => $this->captioned($pm, $pointer),
            'carveBlock' => $this->blockAtom(Kit::carveOf($pm)),
            'codeBlock' => $this->codeBlock($pm),
            'horizontalRule' => $this->with(['type' => 'thematic_break'], Kit::treeFields(Kit::carveOf($pm))),
            'bulletList', 'orderedList', 'taskList' => $this->listNode($pm, $pointer),
            'carveDefinitionList' => $this->mixed($pm, 'definition_list', $pointer),
            'carveLineBlock' => $this->mixed($pm, 'line_block', $pointer),
            'table' => $this->table($pm, $pointer),
            default => throw new CarveOptionError(
                'doc',
                sprintf('ProseMirrorToCarve: no Carve node for the ProseMirror node "%s"', $type),
            ),
        };
    }

    /**
     * @phpstan-param EditorNode $pm
     *
     * @param array<string, scalar|EditorNode|null> $pm
     * @param string $pointer
     *
     * @return array{type: 'paragraph', role?: 'image', children: list<EditorNode>}
     */
    private function blockImage(array $pm, string $pointer): array
    {
        $image = $this->image($pm, $this->figureLine === $pointer);
        $paragraph = ['type' => NodeType::Paragraph->value];
        if ($this->roles->singleLine($image)) {
            $paragraph['role'] = NodeType::Image->value;
        }
        $paragraph['children'] = [$this->tag($image, $pointer)];

        return $paragraph;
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
        $content = $this->content($pm);
        if ($entry->as === null) {
            [$node, $call] = $this->mappedCallbackNode($pm, $entry, $position, $pointer);

            if (($this->helperCalls[$node] ?? null) !== $call) {
                $this->json->forget($node);
            }
            $encoded = $this->json->node($node);
            $this->restoreCallbackPointers($node, $encoded);
            $encoded = Kit::map($encoded);
            if ($position === 'block' && $node instanceof BlockContent && !$this->documentBlocks->place($encoded, $pointer)) {
                $this->mappedBlocks[$pointer] = $node;
            }

            return $encoded;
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
            'attrs' => Kit::mappedAttrs($entry, Kit::map($pm['attrs'] ?? null)),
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
        $definitions = new DeferredDefinitions();
        $previous = $this->activeMappingCall;
        $call = ++$this->nextMappingCall;
        $this->activeMappingCall = $call;
        try {
            $node = $toTree($pm, [
                'position' => $position,
                'blocks' => fn (array $content): array => $this->typedBlocks($content, $pointer, $definitions),
                'inlines' => fn (array $content): array => $this->typedInlines($content, $pointer, $definitions),
            ]);
        } finally {
            $definitions->release();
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
        return $this->textblocks ??= Kit::inverse(Kit::TEXTBLOCKS) + [Kit::MEDIA => ['paragraph', []]];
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

        if ($type === NodeType::DefinitionList->value && (Kit::carveOf($pm)['$loose'] ?? false) !== true) {
            return $node;
        }
        $children = $this->blocks($this->content($pm), $pointer);

        return $node + ['children' => $type === NodeType::LineBlock->value ? $this->lines->split($children) : $children];
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @return array<string, mixed>|null
     */
    private function captioned(array $pm, string $pointer): ?array
    {
        $content = $this->content($pm);
        $caption = $content[1] ?? null;
        // An empty caption the editor made (to fill the wrapper) is no caption.
        $empty = $caption === null || (Kit::carveOf($caption)['$empty'] ?? null) !== true && !$this->hasContent($caption);
        $body = $pointer . '/content/0';
        $outer = $this->figureLine;
        $this->figureLine = $empty ? null : $body;
        $node = isset($content[0]) ? $this->block($content[0], $body) : null;
        $this->figureLine = $outer;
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
        $node = $this->with(['type' => 'code_block'], Kit::treeFields($carve, 'code_block'));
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
     * @param bool $preferValue
     */
    private function textOf(array $pm, bool $preferValue = false): string
    {
        if ($preferValue) {
            $value = Kit::map($pm['attrs'] ?? null)['value'] ?? null;
            if (is_string($value)) {
                return $value;
            }
        }

        $text = '';
        foreach ($this->content($pm) as $child) {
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
        $type = Kit::str($carve['$type'] ?? $tree);
        $node = $this->with(['type' => $type], Kit::treeFields($carve, $type));
        $attrs = Kit::map($pm['attrs'] ?? null);
        foreach ($owned as $key) {
            if (isset($attrs[$key])) {
                $node[$key] = $attrs[$key];
            }
        }
        $content = $this->content($pm);
        $loose = ($carve['$loose'] ?? null) === true;
        $inline = ($carve['$inline'] ?? null) === true || $this->loadedInline($content);
        $outer = $this->captionedLine;
        $original = Kit::str($carve['$originalMedia'] ?? null);
        $this->captionedLine = $this->figureLine === $pointer
            && ($original === '' || $original !== (Kit::map($content[0]['attrs'] ?? null)['alt'] ?? null));
        try {
            $children = $this->inlines($content, $pointer, block: !$loose);
        } finally {
            $this->captionedLine = $outer;
        }
        if ($loose) {
            $node['$whole'] = true;
        } else {
            $kind = $this->cellLine === $pointer ? 'cell_paragraph' : $type;
            $spaces = $inline || ($this->cellLine === $pointer && $this->dataTable);
            $children = $this->edits->tidy($children, $kind, $spaces, $this->caption);
        }
        $node['children'] = $children;

        $anyForm = $this->figureLine === $pointer || (($carve['$anyForm'] ?? null) === true && isset($node['role']));

        if ($type !== NodeType::Paragraph->value) {
            return $node;
        }

        return $this->roles->apply($node, $this->caption || $inline, $anyForm, $this->figureLine === $pointer, $original);
    }

    /**
     * @param array<int, EditorNode> $content
     */
    private function loadedInline(array $content): bool
    {
        foreach ($content as $child) {
            if ((Kit::carveOf($child)['$inline'] ?? null) === true) {
                return true;
            }
        }

        return false;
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
        $content = $this->content($pm);
        $offset = 0;
        if (($content[0]['type'] ?? null) === 'carveTitle') {
            $title = $this->inlines($this->content($content[0]), $pointer . '/content/0');
            $title = $this->lines->spaced($title);
            if ((Kit::carveOf($content[0])['$loose'] ?? false) !== true) {
                $title = $this->edits->title($title);
            }
            if ($title !== []) {
                $node['title'] = $title;
            }
            $content = array_slice($content, 1);
            $offset = 1;
        }
        $outer = $this->caption;
        $this->caption = $tree === 'caption';
        $node['children'] = $this->blocks($content, $pointer, $offset);
        $this->caption = $outer;

        return $node;
    }

    /**
     * @return array{kind: 'ordered', style: '1', delimiter: '.'}|array{kind: 'bullet', char: '-'}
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
        return array_filter($this->content($pm), fn (array $c): bool => !$this->isPlaceholder($c)) !== [];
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
        $node = $this->with(['type' => 'list', 'spacing' => 'tight'], $fields);
        $node['marker'] = $this->marker($pm, Kit::map($fields['marker'] ?? null));
        $children = [];
        foreach ($this->content($pm) as $at => $item) {
            $path = $pointer . '/content/' . $at;
            $child = $this->listItem($item, $path);
            if ($child['children'] !== [] || (Kit::carveOf($item)['$empty'] ?? false) === true) {
                $children[] = $this->tag($child, $path);
            }
        }
        $node['children'] = $children;

        return $children === [] ? null : $node;
    }

    /**
     * @param array<string, mixed> $pm
     * @param array<string, mixed> $marker
     *
     * @return array<string, mixed>
     */
    private function marker(array $pm, array $marker): array
    {
        $type = Kit::str($pm['type'] ?? null);
        $wanted = match ($type) {
            'orderedList' => 'ordered',
            'bulletList' => 'bullet',
            default => null,
        };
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
        $child['children'] = $this->blocks($this->content($item), $pointer);

        return $child;
    }

    /**
     * The values a declared mark writes, in declaration order.
     *
     * @template TValue
     *
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     * @param array<string, TValue> $attrs
     *
     * @return array<string, string>
     */
    private function declaredMarkAttrs(MappingEntry $entry, array $attrs): array
    {
        $owned = [];
        foreach ($entry->attributes ?? [] as $name) {
            $value = $attrs[$name] ?? null;
            if ($value !== null) {
                $owned[$name] = is_string($value) ? $value : json_encode(
                    $value,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                    DeepJson::DEPTH,
                );
            }
        }

        return $owned;
    }

    /**
     * @param array<string, mixed> $carve
     *
     * @return array<string, mixed>
     */
    private function blockAtom(array $carve): array
    {
        $private = ['$index' => true, '$literalCr' => true, '$explicitHeader' => true, '$tables' => true];
        $node = Kit::map(Kit::clean(array_diff_key($carve, $private)));

        return Kit::map($this->formats->mark($node, $carve['$tables'] ?? null));
    }
}

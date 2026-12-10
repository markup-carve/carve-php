<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Inline\Chars;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

/**
 * A cohesive part of the tree migration.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
trait TreeMigrationNodes
{
    /**
     * @param array<string, mixed> $old
     * @param string $path
     *
     * @return array<int, array<string, mixed>>
     */
    private function node(array $old, string $path): array
    {
        $type = $old['type'] ?? null;
        $simple = $this->simpleNode($old, $path);
        if ($simple !== null) {
            return [$simple];
        }
        if ($type === 'critic_substitution' || $type === 'substitution') {
            return $this->substitution($old, $path);
        }
        if ($type === 'cell_wrap') {
            return [['type' => 'text', 'value' => ' '] + (isset($old['pos']) ? ['pos' => $old['pos']] : [])];
        }
        $node = $old;
        $node['type'] = match ($type) {
            'escaped_text' => 'text', 'rubyPair' => 'ruby_pair', 'heading_ref' => 'xref', default => $type,
        };
        $this->slots($node, $old, $path);
        $this->at = $path;
        $this->fields($node, is_string($type) ? $type : '');
        $this->attrs($node);
        $this->shape($node, $old, is_string($type) ? $type : '');
        $this->coalesce($node);

        return $type === 'figure' ? $this->figure($node) : [$node];
    }

    /**
     * @param array<string, mixed> $old
     * @param string $path
     *
     * @return array<string, mixed>|null
     */
    private function simpleNode(array $old, string $path): ?array
    {
        $type = $old['type'] ?? null;
        if (
            $type === 'text' && isset($old['value']) && !isset($old['attrs'])
            && count($old) === (isset($old['pos']) ? 3 : 2)
        ) {
            return $old;
        }
        $only = is_array($old['children'] ?? null) && count($old['children']) === 1
            ? self::object($old['children'][0] ?? null) : null;
        if (
            $type === 'paragraph' && $only !== null
            && count($old) === (isset($old['pos']) ? 3 : 2)
            && ($only['type'] ?? null) === 'text'
        ) {
            $old['children'] = $this->node($only, $path . '/children/0');

            return $old;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $path
     */
    private function slots(array &$node, array $old, string $path): void
    {
        foreach (self::SLOTS as $slot) {
            if (isset($old[$slot]) && is_array($old[$slot]) && array_is_list($old[$slot])) {
                $node[$slot] = $this->nodes($old[$slot], $path . '/' . $slot);
            }
        }
        foreach (['items', 'cells', 'inline'] as $slot) {
            if (isset($node[$slot]) && !isset($old['children'])) {
                $node['children'] = $node[$slot];
            }
            unset($node[$slot]);
        }
        $caption = self::object($old['caption'] ?? null);
        if ($caption !== null) {
            $node['caption'] = $this->node($caption, $path . '/caption')[0];
        } elseif (is_array($old['caption'] ?? null) && array_is_list($old['caption'])) {
            $node['caption'] = [

                'type' => 'caption',
                'children' => [
                    ['type' => 'paragraph', 'children' => $this->nodes($old['caption'], $path . '/caption')],
                ],
            ];
        }
        $target = self::object($old['target'] ?? null);
        if (($old['type'] ?? null) === 'figure' && $target !== null) {
            $node['kind'] = $this->node($target, $path . '/target')[0];
        }
    }

    /**
     * @param array<string, mixed> $old
     * @param string $path
     *
     * @return array<int, array<string, mixed>>
     */
    private function substitution(array $old, string $path): array
    {
        $previous = is_array($old['old'] ?? null) ? $this->nodes($old['old'], $path . '/old')
            : [['type' => 'text', 'value' => is_string($old['old'] ?? null) ? $old['old'] : '']];
        $next = is_array($old['new'] ?? null) ? $this->nodes($old['new'], $path . '/new')
            : [['type' => 'text', 'value' => is_string($old['new'] ?? null) ? $old['new'] : '']];
        // T-001: the split leaves no single node for the attributes.
        $attrs = self::object($old['attrs'] ?? null);
        if ($attrs !== null && $attrs !== []) {
            $this->lose($path . '/attrs', 'a substitution splits into delete and insert; its attributes are dropped');
        }
        $pos = isset($old['pos']) ? ['pos' => $old['pos']] : [];

        return [
            ['type' => 'delete', 'children' => $previous] + $pos,
            ['type' => 'insert', 'children' => $next] + $pos,
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param string $type
     */
    private function fields(array &$node, string $type): void
    {
        $map = match ($type) {
            'link', 'image' => ['form' => 'refForm', 'title' => 'tooltip'],
            'xref', 'heading_ref' => ['form' => 'display'],
            'link_reference_definition' => ['title' => 'tooltip', 'label' => 'key'],
            'code_block' => ['content' => 'value', 'lang' => 'syntax', 'header' => 'title', 'label' => 'groupLabel'],
            'div', 'directive', 'admonition' => ['label' => 'groupLabel'],
            'raw_block', 'raw_inline', 'literal_inline', 'frontmatter', 'math' => ['content' => 'value'],
            'critic_comment' => ['text' => 'value'],
            'footnote', 'footnote_ref', 'citation_definition' => ['label' => 'key'],
            'abbreviation', 'abbreviation_def' => ['abbr' => 'key'],
            'mention' => ['user' => 'target'],
            'inline_extension' => ['content' => 'children'],
            default => [],
        };
        foreach ($map as $from => $to) {
            if (isset($node[$from]) && !isset($node[$to])) {
                $node[$to] = $node[$from];
            }
            unset($node[$from]);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function shape(array &$node, array $old, string $type): void
    {
        if ($type === 'document') {
            $node['astVersion'] = AstVersion::CURRENT;
            if (is_array($node['stages'] ?? null)) {
                $node['stages'] = array_values(array_filter($node['stages'], static fn ($stage): bool => $stage !== 'blockImagePromotion'));
            }
            if (is_array($node['children'] ?? null) && $node['children'] !== [] && $this->allPositioned($node['children'])) {
                usort($node['children'], fn ($a, $b): int => $this->nodeStart($a) <=> $this->nodeStart($b));
            }
        }
        $this->containerShape($node, $old, $type);
        $this->promoteImages($node);
        $this->referenceShape($node, $old, $type);
        $this->inlineShape($node, $old, $type);
        $this->blockShape($node, $old, $type);
        $this->admonition($node, $old, $type);
        $this->dropOldFields($node, $type);
    }

    /**
     * @param array<mixed> $children
     */
    private function allPositioned(array $children): bool
    {
        foreach ($children as $child) {
            if (!is_array($child) || !is_array($child['pos'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function nodeStart(mixed $node): int
    {
        $position = is_array($node) ? ($node['pos'] ?? null) : null;

        return is_array($position) && is_int($position['startOffset'] ?? null) ? $position['startOffset'] : 0;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function containerShape(array &$node, array $old, string $type): void
    {
        if ($type === 'list') {
            $this->listShape($node, $old);
        }
        if ($type === 'list_item') {
            $this->itemShape($node, $old);
        }
        if ($type === 'line_block') {
            $this->lineBlock($node);
        }
        if ($type === 'table') {
            $this->table($node, $old);
        }
        if ($type === 'table_cell') {
            $this->cell($node, $old);
        }
        if ($type === 'smart_punctuation') {
            $this->punctuation($node, $old);
        }
        if ($type === 'figure') {
            $this->figureShape($node);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function punctuation(array &$node, array $old): void
    {
        $kind = $node['kind'] ?? null;
        $node['source'] = is_string($old['value'] ?? null) ? $old['value'] : '';
        if (is_string($kind) && isset(Tables::SMART_SOURCES[$kind])) {
            $node['source'] = Tables::SMART_SOURCES[$kind];
        }
        if (is_string($kind) && isset(Tables::SMART_GLYPHS[$kind])) {
            $node['glyph'] = Tables::SMART_GLYPHS[$kind];
        } else {
            foreach (Tables::SMART_RUNS as [$name, $glyph]) {
                if ($name === $kind) {
                    $node['glyph'] = $glyph;

                    break;
                }
            }
        }
        unset($node['value']);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function admonition(array &$node, array $old, string $type): void
    {
        if (
            $type === 'admonition' && is_string($old['kind'] ?? null) && !in_array(
                $old['kind'],
                ['note', 'tip', 'warning', 'danger', 'info', 'success', 'example', 'quote'],
                true,
            )
        ) {
            $node['type'] = 'div';
            $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
            $classes = is_array($attrs['classes'] ?? null) ? $attrs['classes'] : [];
            $node['attrs'] = $attrs + ['classes' => [$old['kind'], ...$classes]];
            $node['attrs']['classes'] = [$old['kind'], ...$classes];
            unset($node['kind']);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param string $type
     */
    private function dropOldFields(array &$node, string $type): void
    {
        foreach (['cellWraps', 'continuationLines', 'sourceContent', 'boldItalic', 'rawRef', 'status'] as $field) {
            unset($node[$field]);
        }
        if ($type === 'block_quote') {
            unset($node['fenced']);
        }
        if ($type === 'table') {
            unset($node['sourceFormat'], $node['separatorWidths']);
        }
        if ($type === 'definition_list') {
            unset($node['spacing'], $node['loose']);
        }
        if ($type === 'table_body') {
            unset($node['headRows']);
        }
        if ($type === 'citation_group') {
            unset($node['mode']);
        }
        if ($type === 'thematic_break') {
            unset($node['marker']);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function referenceShape(array &$node, array $old, string $type): void
    {
        if ($type === 'xref' || $type === 'heading_ref') {
            if (is_string($old['target'] ?? null)) {
                $node['key'] = Chars::fold($old['target']);
                unset($node['target']);
            }
            $node['namespace'] = 'heading';
        }
        if ($type === 'link' || $type === 'image') {
            $this->linkReference($node, $old);
        }
        if ($type === 'autolink' && ($node['text'] ?? null) === ($node['href'] ?? null)) {
            unset($node['text']);
        }
        $namespace = match ($type) {
            'footnote', 'footnote_ref' => 'footnote',
            'citation', 'citation_definition' => 'citation',
            'abbreviation', 'abbreviation_def' => 'abbr',
            'link_reference_definition' => 'link',
            default => null,
        };
        if ($namespace !== null && is_string($node['key'] ?? null)) {
            $node['key'] = Chars::fold($node['key']);
            $node['namespace'] = $namespace;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function linkReference(array &$node, array $old): void
    {
        $raw = is_string($old['rawRef'] ?? null) ? $old['rawRef'] : null;
        if (($old['type'] ?? null) === 'image' && $raw !== null && str_starts_with($raw, '!')) {
            $raw = substr($raw, 1);
        }
        $collapsed = $this->collapsedKey($raw);
        if ($collapsed !== null) {
            $node['refForm'] ??= 'collapsed';
        }
        $key = $collapsed ?? (is_string($node['key'] ?? null) ? $node['key'] : ($old['ref'] ?? null));
        if (is_string($key)) {
            $node['key'] = Chars::fold($key);
            $node['namespace'] = 'link';
            $node['refForm'] ??= 'full';
            unset($node['tooltip']);
            $this->emptyDestination($node, $old);
        }
        unset($node['ref'], $node['resolved']);
    }

    private function collapsedKey(?string $raw): ?string
    {
        if ($raw === null || !str_ends_with($raw, '][]')) {
            return null;
        }
        $at = strrpos($raw, '][]');

        return $at !== false && $at > 0 ? substr($raw, 1, $at - 1) : null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function emptyDestination(array &$node, array $old): void
    {
        if (($old['resolved'] ?? null) === true) {
            return;
        }
        if (($node['href'] ?? null) === '') {
            unset($node['href']);
        }
        if (($node['src'] ?? null) === '') {
            unset($node['src']);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function inlineShape(array &$node, array $old, string $type): void
    {
        if ($type === 'mention') {
            $node['kind'] ??= 'user';
        }
        if ($type === 'citation') {
            $this->citation($node, $old);
        }
        if ($type === 'math') {
            $node['display'] = ($old['display'] ?? null) === true;
            if (is_string($old['label'] ?? null) && $node['display']) {
                $node['numberPrefix'] = $old['label'];
            } elseif (is_string($old['label'] ?? null)) {
                $this->lose($this->at . '/label', 'inline math has no number prefix');
            }
            unset($node['label']);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function citation(array &$node, array $old): void
    {
        if (($old['suppressAuthor'] ?? null) === true) {
            $node['mode'] = 'suppress-author';
        }
        $locator = $old['locatorValue'] ?? null;
        if (isset($old['locatorLabel']) || $locator !== null) {
            $node['locator'] = [
                ...(is_string($old['locatorLabel'] ?? null) ? ['label' => $old['locatorLabel']] : []),
                'children' => is_array($locator) ? $this->nodes($locator, $this->at . '/locator/children')
                    : (is_string($locator) ? [['type' => 'text', 'value' => $locator]] : []),
            ];
        }
        unset($node['suppressAuthor'], $node['locatorLabel'], $node['locatorValue']);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     * @param string $type
     */
    private function blockShape(array &$node, array $old, string $type): void
    {
        if ($type === 'paragraph') {
            $this->paragraph($node, $old);
        }
        if ($type === 'comment') {
            $this->comment($node, $old);
        }
        if (in_array($type, ['code_block', 'div', 'admonition', 'directive'], true) && is_string($node['title'] ?? null)) {
            $node['title'] = [['type' => 'text', 'value' => $node['title']]];
        }
        if ($type === 'code_block' && is_array($node['title'] ?? null)) {
            $this->codeTitle($node);
        }
        if ($type === 'include' && is_array($old['options'] ?? null) && array_is_list($old['options'])) {
            $this->includeOptions($node, $old['options']);
        }
        if (
            $type === 'frontmatter' && is_string($node['value'] ?? null) && $node['value'] !== ''
            && !str_ends_with($node['value'], "\n")
        ) {
            $node['value'] .= "\n";
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function codeTitle(array &$node): void
    {
        $attrs = self::object($node['attrs'] ?? null);
        if ($attrs === null || !is_array($attrs['keyValues'] ?? null)) {
            return;
        }
        if (array_is_list($attrs['keyValues'])) {
            $attrs['keyValues'] = array_values(array_filter(
                $attrs['keyValues'],
                static fn ($pair): bool => !is_array($pair) || ($pair[0] ?? null) !== 'title',
            ));
        } else {
            unset($attrs['keyValues']['title']);
        }
        if ($attrs['keyValues'] === []) {
            unset($attrs['keyValues']);
        }
        if ($attrs === [] || (array_keys($attrs) === ['order'])) {
            unset($node['attrs']);
        } else {
            $node['attrs'] = $attrs;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function paragraph(array &$node, array $old): void
    {
        if (($old['blockImage'] ?? null) === true) {
            $node['role'] = 'image';
        }
        if (($old['blockMath'] ?? null) === true) {
            $node['role'] = 'math';
        }
        $children = $this->nodeList($node['children'] ?? null);
        if (count($children) === 1 && !isset($node['role'])) {
            $role = $this->singleChildRole($children[0]);
            if ($role !== null) {
                $node['role'] = $role;
            }
        }
        unset($node['blockImage'], $node['blockMath']);
    }

    /**
     * @param array<string, mixed> $child
     */
    private function singleChildRole(array $child): ?string
    {
        if (($child['type'] ?? null) === 'math' && ($child['display'] ?? false) === true && ($child['value'] ?? '') !== '') {
            return 'math';
        }
        if (($child['type'] ?? null) !== 'image') {
            return null;
        }
        $pos = self::object($child['pos'] ?? null);

        return $pos === null || ($pos['startLine'] ?? null) === ($pos['endLine'] ?? null) ? 'image' : null;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function comment(array &$node, array $old): void
    {
        $node['value'] = $old['content'] ?? $old['value'] ?? '';
        $node['form'] = $old['form'] ?? (($old['block'] ?? false) === true
            ? 'block' : ((($old['delimited'] ?? false) === true) ? 'braced' : 'line'));
        unset($node['content'], $node['block'], $node['delimited']);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<mixed> $pairs
     */
    private function includeOptions(array &$node, array $pairs): void
    {
        $options = [];
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !is_string($pair[0] ?? null) || !is_string($pair[1] ?? null)) {
                continue;
            }
            [$name, $value] = $pair;
            $value = trim($value, "\"'");
            $options[$name] = match ($name) {
                'shift' => $value === 'auto' ? 'auto' : (int)$value,
                'code' => $value === '' ? true : $value,
                'cols' => str_contains($value, ',') ? array_map(trim(...), explode(',', $value)) : $value,
                default => $value,
            };
        }
        $node['options'] = $options;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function promoteImages(array &$node): void
    {
        if (
            !in_array($node['type'] ?? null, [
                'document', 'block_quote', 'div', 'admonition', 'directive',
                'section', 'figure', 'figure_group', 'list_item', 'definition_description', 'caption',
            ], true)
            || !is_array($node['children'] ?? null)
        ) {
            return;
        }
        foreach ($node['children'] as $at => $child) {
            if (is_array($child) && ($child['type'] ?? null) === 'image') {
                $node['children'][$at] = ['type' => 'paragraph', 'role' => 'image', 'children' => [$child]]
                    + (isset($child['pos']) ? ['pos' => $child['pos']] : []);
            }
        }
    }
}

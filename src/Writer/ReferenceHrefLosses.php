<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Slug;

final class ReferenceHrefLosses
{
    /**
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, mixed> $options
     */
    public static function apply(array $tree, WriteResult $written, array $options): WriteResult
    {
        if (!str_contains($written->source, '[')) {
            return $written;
        }
        $definitionLost = self::definitionLoss($tree, $written->diagnostics);
        $definitions = self::treeDefinitions($tree);
        if (!$definitionLost && self::allLinksMatch($tree, $definitions)) {
            return $written;
        }
        $links = [];
        $hasHeading = false;
        self::scan($tree, '', $links, $hasHeading);
        if ($links === []) {
            return $written;
        }

        return self::withLosses($tree, $written, $options, $definitions, $definitionLost, $links, $hasHeading);
    }

    /**
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, mixed> $options
     * @param array<string, string> $definitions
     * @param bool $definitionLost
     * @param list<array{string, string, string, string|null, int, int}> $links
     * @param bool $hasHeading
     */
    private static function withLosses(
        array $tree,
        WriteResult $written,
        array $options,
        array $definitions,
        bool $definitionLost,
        array $links,
        bool $hasHeading,
    ): WriteResult {
        $parsed = null;
        if ($definitionLost) {
            $definitions = self::sourceDefinitions($written->source, $parsed);
        }
        $headings = $hasHeading ? self::simpleHeadings($tree, $written) : null;
        $external = self::externalKeys($options);
        $entries = $written->diagnostics;
        $reported = [];
        foreach ($entries as $entry) {
            $reported[$entry->path ?? ''] = true;
        }
        foreach ($links as [$path, $rawKey, $href, $form, $start, $end]) {
            $key = Chars::fold($rawKey);
            if (!array_key_exists($key, $definitions) && isset($external[$key])) {
                continue;
            }
            $target = $definitions[$key] ?? null;
            if ($target === null && $form !== 'shortcut' && $hasHeading) {
                $headings ??= self::sourceHeadings($written->source, $parsed);
                $target = $headings[self::headingKey($rawKey)] ?? null;
            }
            if ($href === $target || isset($reported[$path . '/href']) || self::nodeLost($entries, $path)) {
                continue;
            }
            $entries[] = new Diagnostic(
                'field-unspellable',
                'warning',
                'render-loss',
                'Carve source cannot spell the field href of a link node here',
                $path . '/href',
                $start,
                $end,
            );
            $reported[$path . '/href'] = true;
        }

        return count($entries) === count($written->diagnostics) ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, $entries));
    }

    /**
     * The common successful case needs only values, not every reference path or another parse.
     *
     * @param array<mixed> $node
     * @param array<string, string> $definitions
     */
    private static function allLinksMatch(array $node, array $definitions): bool
    {
        if (
            ($node['type'] ?? null) === 'link' && is_string($node['key'] ?? null)
            && is_string($node['href'] ?? null)
        ) {
            $key = Chars::fold($node['key']);
            if (!array_key_exists($key, $definitions) || $definitions[$key] !== $node['href']) {
                return false;
            }
        }
        foreach ($node as $field => $value) {
            if (
                is_array($value) && !isset(TreeDepth::OPAQUE_FIELDS[$field])
                && !in_array($field, ['attrs', 'pos'], true) && !self::allLinksMatch($value, $definitions)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The JS writer records only the first loss of a node, even when two of its fields cannot read back.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param string $path
     */
    private static function nodeLost(array $entries, string $path): bool
    {
        foreach ($entries as $entry) {
            if (!in_array($entry->code, ['field-unspellable', 'structure-unspellable'], true)) {
                continue;
            }
            $at = $entry->path ?? '';
            if ($at === $path || (str_starts_with($at, $path . '/') && !str_contains(substr($at, strlen($path) + 1), '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $value
     * @param string $path
     * @param list<array{string, string, string, string|null, int, int}> $links
     * @param bool $hasHeading
     */
    private static function scan(array $value, string $path, array &$links, bool &$hasHeading): void
    {
        $type = $value['type'] ?? null;
        if ($type === 'heading') {
            $hasHeading = true;
        } elseif ($type === 'link' && is_string($value['key'] ?? null) && is_string($value['href'] ?? null)) {
            [$start, $end] = self::offsets($value['pos'] ?? null);
            $links[] = [
                $path, $value['key'], $value['href'], is_string($value['refForm'] ?? null) ? $value['refForm'] : null,
                $start, $end,
            ];
        }
        foreach ($value as $field => $child) {
            if (!is_array($child) || isset(TreeDepth::OPAQUE_FIELDS[$field]) || in_array($field, ['attrs', 'pos'], true)) {
                continue;
            }
            $step = str_replace(['~', '/'], ['~0', '~1'], (string)$field);
            self::scan($child, $path . '/' . $step, $links, $hasHeading);
        }
    }

    /**
     * @return array{int, int}
     */
    private static function offsets(mixed $pos): array
    {
        if (is_array($pos) && is_int($pos['startOffset'] ?? null) && is_int($pos['endOffset'] ?? null)) {
            return [$pos['startOffset'], $pos['endOffset']];
        }

        return TreeEncoder::offsets($pos) ?? [-1, -1];
    }

    /**
     * @param array<string, mixed> $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private static function definitionLoss(array $tree, array $diagnostics): bool
    {
        $children = $tree['children'] ?? null;
        if (!is_array($children)) {
            return false;
        }
        foreach ($children as $at => $child) {
            if (!is_array($child) || ($child['type'] ?? null) !== 'link_reference_definition') {
                continue;
            }
            $path = '/children/' . $at;
            foreach ($diagnostics as $entry) {
                if ($entry->path === $path || str_starts_with($entry->path ?? '', $path . '/')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $tree
     *
     * @return array<string, string>
     */
    private static function treeDefinitions(array $tree): array
    {
        $first = [];
        $children = $tree['children'] ?? null;
        if (!is_array($children)) {
            return [];
        }
        foreach ($children as $child) {
            if (
                is_array($child) && ($child['type'] ?? null) === 'link_reference_definition'
                && is_string($child['key'] ?? null) && is_string($child['href'] ?? null)
            ) {
                $key = Chars::fold($child['key']);
                $first[$key] ??= $child['href'];
            }
        }

        return $first;
    }

    /**
     * @param-out \MarkupCarve\Carve\Node $parsed
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Node|null $parsed
     *
     * @return array<string, string>
     */
    private static function sourceDefinitions(string $source, ?Node &$parsed): array
    {
        $parsed ??= Carve::parse($source);
        $first = [];
        foreach ($parsed->children ?? [] as $child) {
            if (
                $child->type === 'link_reference_definition' && is_string($child->f['key'] ?? null)
                && is_string($child->f['href'] ?? null)
            ) {
                $key = Chars::fold($child->f['key']);
                $first[$key] ??= $child->f['href'];
            }
        }

        return $first;
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, true>
     */
    private static function externalKeys(array $options): array
    {
        $keys = [];
        $provided = $options['linkKeys'] ?? null;
        if (!is_array($provided)) {
            return [];
        }
        foreach (array_keys($provided) as $key) {
            $keys[Chars::fold((string)$key)] = true;
        }

        return $keys;
    }

    private static function headingKey(string $key): string
    {
        $nodes = InlineRunner::parse($key, [0, strlen($key)], new InlineContext());

        return Resolver::nfc(Chars::fold(PlainText::of($nodes)));
    }

    /**
     * A plain heading with its current generated ID resolves without another parse of the written document.
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     *
     * @return array<string, string>|null
     */
    private static function simpleHeadings(array $tree, WriteResult $written): ?array
    {
        if (str_contains($written->source, '{') || $written->diagnostics !== []) {
            return null;
        }
        $headings = [];
        $seen = [];
        $children = $tree['children'] ?? null;
        if (!is_array($children)) {
            return null;
        }
        foreach ($children as $child) {
            if (!is_array($child)) {
                return null;
            }
            $type = $child['type'] ?? null;
            if ($type === 'paragraph' || $type === 'link_reference_definition') {
                continue;
            }
            $attrs = $child['attrs'] ?? null;
            if (
                $type !== 'heading' || (is_array($attrs) && isset($attrs['id']))
                || !is_string($child['generatedId'] ?? null)
            ) {
                return null;
            }
            $plain = self::simpleText($child['children'] ?? null);
            $id = $child['generatedId'];
            if ($plain === null || Slug::of($plain, 'keep-case') !== $id || isset($seen[$id])) {
                return null;
            }
            $seen[$id] = true;
            $key = Resolver::nfc(Chars::fold($plain));
            if ($key !== '') {
                $headings[$key] ??= '#' . $id;
            }
        }

        return $headings;
    }

    /**
     * @param mixed $children
     */
    private static function simpleText(mixed $children): ?string
    {
        if (!is_array($children)) {
            return null;
        }
        $plain = '';
        foreach ($children as $child) {
            if (!is_array($child) || ($child['type'] ?? null) !== 'text' || !is_string($child['value'] ?? null)) {
                return null;
            }
            $plain .= $child['value'];
        }

        return $plain;
    }

    /**
     * @param-out \MarkupCarve\Carve\Node $parsed
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Node|null $parsed
     *
     * @return array<string, string>
     */
    private static function sourceHeadings(string $source, ?Node &$parsed): array
    {
        $parsed ??= Carve::parse($source);
        $headings = [];
        self::collectHeadings($parsed, $headings);

        return $headings;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string> $headings
     */
    private static function collectHeadings(Node $node, array &$headings): void
    {
        if ($node->type === 'heading') {
            $attrs = $node->f['attrs'] ?? null;
            $id = $attrs instanceof Attrs ? $attrs->id : null;
            $id ??= $node->f['generatedId'] ?? null;
            $key = Resolver::nfc(Chars::fold(PlainText::of($node->children ?? [])));
            if ($key !== '' && is_string($id)) {
                $headings[$key] ??= '#' . $id;
            }
        }
        foreach ($node->children ?? [] as $child) {
            self::collectHeadings($child, $headings);
        }
        foreach ($node->f as $value) {
            self::headingsInValue($value, $headings);
        }
    }

    /**
     * @param mixed $value
     * @param array<string, string> $headings
     */
    private static function headingsInValue(mixed $value, array &$headings): void
    {
        if ($value instanceof Node) {
            self::collectHeadings($value, $headings);
        } elseif (is_array($value)) {
            foreach ($value as $child) {
                self::headingsInValue($child, $headings);
            }
        }
    }
}

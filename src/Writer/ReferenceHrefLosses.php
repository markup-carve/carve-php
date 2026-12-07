<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Slug;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * Internal engine type.
 *
 * @internal
 */
final class ReferenceHrefLosses
{
    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, mixed> $options
     */
    public static function apply(NodeRead $nodeRead, array $tree, WriteResult $written, array $options): WriteResult
    {
        if (!str_contains($written->source, '[')) {
            return $written;
        }
        $definitionLost = self::definitionLoss($nodeRead, $tree, $written->diagnostics);
        $definitions = self::treeDefinitions($nodeRead, $tree);
        if (!$definitionLost && self::allLinksMatch($nodeRead, $tree, $definitions)) {
            return $written;
        }
        $links = [];
        $hasHeading = false;
        self::scan($nodeRead, $tree, '', $links, $hasHeading);
        if ($links === []) {
            return $written;
        }

        return self::withLosses($nodeRead, $tree, $written, $options, $definitions, $definitionLost, $links, $hasHeading);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, mixed> $options
     * @param array<string, string> $definitions
     * @param bool $definitionLost
     * @param list<array{string, string, string, string|null, int, int}> $links
     * @param bool $hasHeading
     */
    private static function withLosses(
        NodeRead $nodeRead,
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
        $headings = $hasHeading ? self::simpleHeadings($nodeRead, $tree, $written) : null;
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
                Severity::Warning,
                Channel::RenderLoss,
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
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $node
     * @param array<string, string> $definitions
     */
    private static function allLinksMatch(NodeRead $nodeRead, array $node, array $definitions): bool
    {
        $key = $nodeRead->is($node, NodeType::Link) ? $nodeRead->string($node, 'key') : null;
        $href = $key !== null ? $nodeRead->string($node, 'href') : null;
        if ($key !== null && $href !== null) {
            $key = Chars::fold($key);
            if (!array_key_exists($key, $definitions) || $definitions[$key] !== $href) {
                return false;
            }
        }
        foreach ($node as $field => $value) {
            if (
                is_array($value) && !isset(TreeDepth::OPAQUE_FIELDS[$field])
                && !in_array($field, ['attrs', 'pos'], true) && !self::allLinksMatch($nodeRead, $value, $definitions)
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
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<mixed> $value
     * @param string $path
     * @param list<array{string, string, string, string|null, int, int}> $links
     * @param bool $hasHeading
     */
    private static function scan(NodeRead $nodeRead, array $value, string $path, array &$links, bool &$hasHeading): void
    {
        $type = $nodeRead->kind($value);
        if ($type === NodeType::Heading) {
            $hasHeading = true;
        } elseif ($type === NodeType::Link && $nodeRead->string($value, 'key') !== null && $nodeRead->string($value, 'href') !== null) {
            [$start, $end] = self::offsets($value['pos'] ?? null);
            $links[] = [
                $path, $nodeRead->string($value, 'key'), $nodeRead->string($value, 'href'), $nodeRead->string($value, 'refForm'),
                $start, $end,
            ];
        }
        foreach ($value as $field => $child) {
            if (!is_array($child) || isset(TreeDepth::OPAQUE_FIELDS[$field]) || in_array($field, ['attrs', 'pos'], true)) {
                continue;
            }
            $step = str_replace(['~', '/'], ['~0', '~1'], (string)$field);
            self::scan($nodeRead, $child, $path . '/' . $step, $links, $hasHeading);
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
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<string, mixed> $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private static function definitionLoss(NodeRead $nodeRead, array $tree, array $diagnostics): bool
    {
        $children = $nodeRead->children($tree);
        if (!is_array($children)) {
            return false;
        }
        foreach ($children as $at => $child) {
            if (!is_array($child) || !$nodeRead->is($child, NodeType::LinkReferenceDefinition)) {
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
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<string, mixed> $tree
     *
     * @return array<string, string>
     */
    private static function treeDefinitions(NodeRead $nodeRead, array $tree): array
    {
        $first = [];
        $children = $nodeRead->children($tree);
        if (!is_array($children)) {
            return [];
        }
        foreach ($children as $child) {
            if (
                is_array($child) && $nodeRead->is($child, NodeType::LinkReferenceDefinition)
                && $nodeRead->string($child, 'key') !== null && $nodeRead->string($child, 'href') !== null
            ) {
                $key = Chars::fold($nodeRead->string($child, 'key'));
                $first[$key] ??= $nodeRead->string($child, 'href');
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
        $parsed ??= Engine::parse($source);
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

    /**
     * C2-I-084: the heading text a reference key names.
     */
    public static function headingKey(string $key): string
    {
        $nodes = InlineRunner::parse($key, [0, strlen($key)], new InlineContext());

        return Resolver::nfc(Chars::fold(PlainText::of($nodes)));
    }

    /**
     * A plain heading with its current generated ID resolves without another parse of the written document.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     *
     * @return array<string, string>|null
     */
    private static function simpleHeadings(NodeRead $nodeRead, array $tree, WriteResult $written): ?array
    {
        if (str_contains($written->source, '{') || $written->diagnostics !== []) {
            return null;
        }
        $headings = [];
        $seen = [];
        $children = $nodeRead->children($tree);
        if (!is_array($children)) {
            return null;
        }
        foreach ($children as $child) {
            if (!is_array($child)) {
                return null;
            }
            $type = $nodeRead->kind($child);
            if ($type === NodeType::Paragraph || $type === NodeType::LinkReferenceDefinition) {
                continue;
            }
            $attrs = $child['attrs'] ?? null;
            if (
                $type !== NodeType::Heading || (is_array($attrs) && isset($attrs['id']))
                || !is_string($child['generatedId'] ?? null)
            ) {
                return null;
            }
            $plain = self::simpleText($nodeRead, $nodeRead->children($child));
            $id = $child['generatedId'];
            if ($plain === null || Slug::of($plain, HeadingIds::KeepCase) !== $id || isset($seen[$id])) {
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
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param mixed $children
     */
    private static function simpleText(NodeRead $nodeRead, mixed $children): ?string
    {
        if (!is_array($children)) {
            return null;
        }
        $plain = '';
        foreach ($children as $child) {
            if (!is_array($child) || !$nodeRead->is($child, NodeType::Text) || $nodeRead->string($child, 'value') === null) {
                return null;
            }
            $plain .= $nodeRead->string($child, 'value');
        }

        return $plain;
    }

    /**
     * @param-out \MarkupCarve\Carve\Node $parsed
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Node|null $parsed
     *
     * @return array<string, string|null>
     */
    private static function sourceHeadings(string $source, ?Node &$parsed): array
    {
        $parsed ??= Engine::parse($source);
        $headings = [];
        $definitions = [];
        foreach ($parsed->children ?? [] as $child) {
            if ($child->type === 'footnote' && is_string($child->f['key'] ?? null)) {
                $definitions[Chars::fold($child->f['key'])] ??= $child;
            }
        }
        $notes = [];
        $seen = [];
        self::scanHeadingTargets($parsed, $definitions, $headings, $notes, $seen);
        for ($at = 0; isset($notes[$at]); $at++) {
            foreach ($notes[$at]->children ?? [] as $child) {
                self::scanHeadingTargets($child, $definitions, $headings, $notes, $seen);
            }
        }

        return $headings;
    }

    /**
     * @param \MarkupCarve\Carve\Node $root
     * @param array<string, \MarkupCarve\Carve\Node> $definitions
     * @param array<string, string|null> $headings
     * @param list<\MarkupCarve\Carve\Node> $notes
     * @param array<int, true> $seen
     */
    private static function scanHeadingTargets(
        Node $root,
        array $definitions,
        array &$headings,
        array &$notes,
        array &$seen,
    ): void {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->type === 'footnote' || $node->type === 'snippet_definition') {
                continue;
            }
            if ($node->type === 'footnote_ref' || $node->type === 'inline_footnote') {
                $key = $node->f['key'] ?? null;
                $note = $node->type === 'footnote_ref' && is_string($key)
                    ? $definitions[Chars::fold($key)] ?? null : $node;
                self::queueHeadingNote($note, $notes, $seen);

                continue;
            }
            if ($node->type === 'heading') {
                self::recordHeadingTarget($node, $headings);
            }
            $children = Walk::kids($node);
            for ($at = count($children) - 1; $at >= 0; $at--) {
                $pending[] = $children[$at];
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node|null $note
     * @param list<\MarkupCarve\Carve\Node> $notes
     * @param array<int, true> $seen
     */
    private static function queueHeadingNote(?Node $note, array &$notes, array &$seen): void
    {
        if ($note === null || isset($seen[spl_object_id($note)])) {
            return;
        }
        $seen[spl_object_id($note)] = true;
        $notes[] = $note;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string|null> $headings
     */
    private static function recordHeadingTarget(Node $node, array &$headings): void
    {
        $key = Resolver::nfc(Chars::fold(PlainText::of($node->children ?? [])));
        if ($key === '' || array_key_exists($key, $headings)) {
            return;
        }
        $attrs = $node->attrs();
        $id = $attrs instanceof Attrs ? $attrs->id : null;
        $id ??= $node->f['generatedId'] ?? null;
        $headings[$key] = is_string($id) ? '#' . $id : null;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as ReadonlyNode;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\OffsetRange;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * Internal engine type.
 *
 * @internal
 */
final class ReferenceHrefLosses
{
    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $readback
     */
    public static function apply(
        NodeRead $nodeRead,
        ReadonlyNode $tree,
        WriteResult $written,
        array $options,
        ?Document $readback = null,
    ): WriteResult {
        if (!str_contains($written->source, Atom::OPEN)) {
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

        return self::withLosses($nodeRead, $tree, $written, $options, $definitions, $definitionLost, $links, $hasHeading, $readback);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, mixed> $options
     * @param array<string, string> $definitions
     * @param bool $definitionLost
     * @param list<array{string, string, string, string|null, int, int}> $links
     * @param bool $hasHeading
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $readback
     */
    private static function withLosses(
        NodeRead $nodeRead,
        ReadonlyNode $tree,
        WriteResult $written,
        array $options,
        array $definitions,
        bool $definitionLost,
        array $links,
        bool $hasHeading,
        ?Document $readback,
    ): WriteResult {
        $parsed = $readback;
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
                new RecordCode(
                    'field-unspellable',
                ),
                Severity::Warning,
                Channel::RenderLoss,
                'Carve source cannot spell the field href of a link node here',
                $path . '/href',
                (new OffsetRange())($start, $end),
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
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node A node, or a list or map of nodes.
     * @param array<string, string> $definitions
     */
    private static function allLinksMatch(NodeRead $nodeRead, ReadonlyNode|array $node, array $definitions): bool
    {
        $key = $node instanceof ReadonlyNode && $nodeRead->is($node, NodeType::Link) ? $nodeRead->string($node, 'key') : null;
        $href = $key !== null ? $nodeRead->string($node, 'href') : null;
        if ($key !== null && $href !== null) {
            $key = Chars::fold($key);
            if (!array_key_exists($key, $definitions) || $definitions[$key] !== $href) {
                return false;
            }
        }
        foreach ($node instanceof ReadonlyNode ? $nodeRead->writtenFields($node) : $node as $field => $value) {
            if (
                ($value instanceof ReadonlyNode || is_array($value)) && !isset(TreeDepth::OPAQUE_FIELDS[$field])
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
            if (!in_array($entry->code->value, ['field-unspellable', 'structure-unspellable'], true)) {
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
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $value A node, or a list or map of nodes.
     * @param string $path
     * @param list<array{string, string, string, string|null, int, int}> $links
     * @param bool $hasHeading
     */
    private static function scan(NodeRead $nodeRead, ReadonlyNode|array $value, string $path, array &$links, bool &$hasHeading): void
    {
        if ($value instanceof ReadonlyNode) {
            $type = $nodeRead->kind($value);
            $key = $nodeRead->string($value, 'key');
            $href = $nodeRead->string($value, 'href');
            if ($type === NodeType::Heading) {
                $hasHeading = true;
            } elseif ($type === NodeType::Link && $key !== null && $href !== null) {
                [$start, $end] = $nodeRead->offsets($value) ?? [-1, -1];
                $links[] = [$path, $key, $href, $nodeRead->string($value, 'refForm'), $start, $end];
            }
        }
        foreach ($value instanceof ReadonlyNode ? $nodeRead->writtenFields($value) : $value as $field => $child) {
            if (
                (!$child instanceof ReadonlyNode && !is_array($child)) || isset(TreeDepth::OPAQUE_FIELDS[$field])
                || in_array($field, ['attrs', 'pos'], true)
            ) {
                continue;
            }
            $step = str_replace(['~', '/'], ['~0', '~1'], (string)$field);
            self::scan($nodeRead, $child, $path . '/' . $step, $links, $hasHeading);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private static function definitionLoss(NodeRead $nodeRead, ReadonlyNode $tree, array $diagnostics): bool
    {
        $children = $nodeRead->children($tree);
        if (!is_array($children)) {
            return false;
        }
        foreach ($children as $at => $child) {
            if (!$nodeRead->is($child, NodeType::LinkReferenceDefinition)) {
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
     * @param \MarkupCarve\Carve\Ast\Node $tree
     *
     * @return array<string, string>
     */
    private static function treeDefinitions(NodeRead $nodeRead, ReadonlyNode $tree): array
    {
        $first = [];
        $children = $nodeRead->children($tree);
        if (!is_array($children)) {
            return [];
        }
        foreach ($children as $child) {
            if (
                $nodeRead->is($child, NodeType::LinkReferenceDefinition)
                && $nodeRead->string($child, 'key') !== null && $nodeRead->string($child, 'href') !== null
            ) {
                $key = Chars::fold($nodeRead->string($child, 'key'));
                $first[$key] ??= $nodeRead->string($child, 'href');
            }
        }

        return $first;
    }

    /**
     * @param-out \MarkupCarve\Carve\Ast\Node\Document $parsed
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $parsed
     *
     * @return array<string, string>
     */
    private static function sourceDefinitions(string $source, ?Document &$parsed): array
    {
        $parsed ??= (new ReadbackParse())->tree($source);
        $first = [];
        foreach ($parsed->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $first[Chars::fold($child->key)] ??= $child->href;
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
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     *
     * @return array<string, string>|null
     */
    private static function simpleHeadings(NodeRead $nodeRead, ReadonlyNode $tree, WriteResult $written): ?array
    {
        if (str_contains($written->source, Marks::LBRACE) || $written->diagnostics !== []) {
            return null;
        }
        $headings = [];
        $seen = [];
        $children = $nodeRead->children($tree);
        if (!is_array($children)) {
            return null;
        }
        foreach ($children as $child) {
            $type = $nodeRead->kind($child);
            if ($type === NodeType::Paragraph || $type === NodeType::LinkReferenceDefinition) {
                continue;
            }
            $id = $nodeRead->string($child, 'generatedId');
            if (
                $type !== NodeType::Heading || $nodeRead->hasId($child) || $id === null
            ) {
                return null;
            }
            $plain = self::simpleText($nodeRead, $nodeRead->children($child));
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
            if (
                !$child instanceof ReadonlyNode || !$nodeRead->is($child, NodeType::Text)
                || $nodeRead->string($child, 'value') === null
            ) {
                return null;
            }
            $plain .= $nodeRead->string($child, 'value');
        }

        return $plain;
    }

    /**
     * @param-out \MarkupCarve\Carve\Ast\Node\Document $parsed
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $parsed
     *
     * @return array<string, string|null>
     */
    private static function sourceHeadings(string $source, ?Document &$parsed): array
    {
        $parsed ??= (new ReadbackParse())->tree($source);
        $definitions = [];
        foreach ($parsed->children as $child) {
            if ($child instanceof Footnote) {
                $definitions[Chars::fold($child->key)] ??= $child;
            }
        }
        $scan = new HeadingTargets($definitions, new NodeWalker($parsed));
        $scan->scan($parsed);

        return $scan->headings();
    }
}

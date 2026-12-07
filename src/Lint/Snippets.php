<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * C2-N-096 and C2-B-236: the snippet rules, which read the authored tree and its registry.
 *
 * @internal
 */
final class Snippets
{
    /**
     * The inlines whose content is not heading text, so a snippet use inside them does not name the heading.
     *
     * @var array<string, true>
     */
    private const NO_HEADING_TEXT = [
        NodeType::FootnoteRef->value => true,
        NodeType::InlineFootnote->value => true,
        NodeType::Xref->value => true,
        NodeType::Symbol->value => true,
        NodeType::RawInline->value => true,
        NodeType::CriticComment->value => true,
        NodeType::Comment->value => true,
        NodeType::CitationGroup->value => true,
    ];

    /**
     * The findings of the snippet rules on `$document`, as arguments of Context::report().
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $document
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array<array{0: string, 1: int, 2: int, 3: string, 4: array<string, string>}>
     */
    public static function findings(Document $document, string $source, array $options = []): array
    {
        if (!str_contains($source, '{$') && !str_contains($source, '{{')) {
            return [];
        }
        $out = [];
        $tree = new SnippetTree($document);
        $registry = $tree->registry();
        $used = $registry === [] ? [] : $tree->usedNames();
        foreach ($document->children as $index => $child) {
            if ($child instanceof SnippetDefinition) {
                $start = $child->pos?->startOffset;
                $name = $child->name;
                if ($start !== null && !isset($used[$name]) && ($registry[$name] ?? null) === $child) {
                    $out[] = ['unused-snippet', $start + 1, $start + 2 + strlen($name), '/children/' . $index, ['name' => $name]];
                }

                continue;
            }
            if ($child instanceof Paragraph && $child->pos !== null) {
                $range = self::definitionId($child->pos, $source);
                if ($range !== null) {
                    $out[] = ['snippet-definition-id', $range[0], $range[1], '/children/' . $index, []];
                }
            }
        }
        if (($options['headingIds'] ?? HeadingIds::KeepCase->value) !== HeadingIds::Off->value && str_contains($source, '{{')) {
            self::headingIds($tree, $document, '', $out);
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Lint\SnippetTree $tree
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<array{0: string, 1: int, 2: int, 3: string, 4: array<string, string>}> $out
     */
    private static function headingIds(SnippetTree $tree, AstNode $node, string $path, array &$out): void
    {
        if ($node instanceof Heading && !$tree->hasId($node)) {
            $use = $tree->firstHeadingUse($node);
            if ($use !== null && $use->pos !== null) {
                $out[] = ['snippet-in-heading-id', $use->pos->startOffset, $use->pos->endOffset, $path, ['name' => $use->name]];
            }
        }
        foreach (Support::kids($node) as $index => $child) {
            self::headingIds($tree, $child, $path . '/children/' . $index, $out);
        }
        foreach ((array)$node as $key => $value) {
            if ($key === 'children') {
                continue;
            }
            if ($value instanceof AstNode) {
                self::headingIds($tree, $value, $path . '/' . $key, $out);
            } elseif (is_array($value) && array_is_list($value)) {
                self::headingList($tree, $value, $path . '/' . $key, $out);
            } elseif ($value instanceof NodeSlots) {
                foreach ($value->items as $name => $slot) {
                    self::headingList($tree, $slot, $path . '/slots/' . $name, $out);
                }
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Lint\SnippetTree $tree
     * @param array<mixed> $nodes
     * @param string $path
     * @param array<array{0: string, 1: int, 2: int, 3: string, 4: array<string, string>}> $out
     */
    private static function headingList(SnippetTree $tree, array $nodes, string $path, array &$out): void
    {
        foreach ($nodes as $index => $child) {
            if ($child instanceof AstNode) {
                self::headingIds($tree, $child, $path . '/' . $index, $out);
            }
        }
    }

    public static function hasId(Node $node): bool
    {
        $attrs = $node->attrs();

        return $attrs instanceof Attrs && $attrs->id !== null;
    }

    public static function firstHeadingSnippetUse(Node $heading): ?Node
    {
        $first = null;
        $pending = $heading->children ?? [];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (
                isset(self::NO_HEADING_TEXT[$node->type])
                || ($node->kind === NodeType::InlineExtension && ($node->f['name'] ?? '') === 'index')
            ) {
                continue;
            }
            if ($node->kind === NodeType::SnippetUse && $node->start >= 0 && ($first === null || $node->start < $first->start)) {
                $first = $node;
            }
            if ($node->children !== null) {
                array_push($pending, ...$node->children);
            }
        }

        return $first;
    }

    /**
     * The names every authored use names, those inside definitions included (C2-N-096).
     *
     * @param \MarkupCarve\Carve\Node $document
     *
     * @return array<string, true>
     */
    public static function usedNames(Node $document): array
    {
        $names = [];
        $pending = [$document];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node instanceof Node) {
                continue;
            }
            if ($node->kind === NodeType::SnippetUse && is_string($node->f['name'] ?? null)) {
                $names[$node->f['name']] = true;
            }
            Expander::eachList($node, static function (array &$nodes) use (&$pending): void {
                array_push($pending, ...$nodes);
            });
        }

        return $names;
    }

    /**
     * C2-B-236: the marker range of a top-level paragraph whose first line a marker with an id, or an id in the
     * attribute lines above it, made text, or null.
     *
     * @param \MarkupCarve\Carve\Ast\Value\Position $paragraph
     * @param string $source
     *
     * @return array{0: int, 1: int}|null
     */
    private static function definitionId(Position $paragraph, string $source): ?array
    {
        $start = $paragraph->startOffset;
        if (($start > 0 && $source[$start - 1] !== "\n") || ($source[$start] ?? '') !== '{') {
            return null;
        }
        $lineAttrs = new Attrs();
        $end = self::lineEnd($source, $start);
        while (substr($source, $start, 2) !== '{$' && LineShapes::attributeLine($source, $start, $end, $lineAttrs)) {
            $next = strpos($source, "\n", $start);
            if ($next === false || $next + 1 >= $paragraph->endOffset) {
                return null;
            }
            $start = $next + 1;
            $end = self::lineEnd($source, $start);
        }
        if (substr($source, $start, 2) !== '{$') {
            return null;
        }
        $marker = Syntax::marker($source, $start, $end);
        if ($marker === null || (!$marker[3] && $lineAttrs->id === null)) {
            return null;
        }
        $value = $marker[2];
        if (($source[$value] ?? '') !== ' ' || trim(substr($source, $value + 1, $end - $value - 1)) === '') {
            return null;
        }

        return [$start, $value];
    }

    private static function lineEnd(string $source, int $start): int
    {
        $end = strpos($source, "\n", $start);
        $end = $end === false ? strlen($source) : $end;

        return $end > $start && $source[$end - 1] === "\r" ? $end - 1 : $end;
    }
}

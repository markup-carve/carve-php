<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Snippet\Expander;

/**
 * Internal engine type.
 *
 * @internal
 */
final class SnippetFootnotes
{
    /**
     * Source-local references in winning snippet definitions. The source lint sees these even before a copy renders.
     *
     * @return array{0: array<string, true>, 1: list<array{0: int, 1: int, 2: string, 3: string}>}
     */
    public static function authored(Document $document): array
    {
        $notes = self::localNotes($document);
        $winners = [];
        $used = [];
        $unresolved = [];
        $stack = [[$document, '', false]];
        while ($stack !== []) {
            [$node, $path, $inSnippet] = array_pop($stack);
            if ($node instanceof SnippetDefinition) {
                if (isset($winners[$node->name])) {
                    continue;
                }
                $winners[$node->name] = true;
                $inSnippet = true;
            }
            if ($inSnippet && $node instanceof FootnoteRef) {
                if (isset($notes[$node->key])) {
                    $used["\0" . $notes[$node->key]] = true;
                } elseif ($node->pos !== null) {
                    $unresolved[] = [$node->pos->startOffset, $node->pos->endOffset, $path, $node->key];
                }
            }
            array_push($stack, ...array_reverse(self::children($node, $path, $inSnippet)));
        }

        return [$used, $unresolved];
    }

    /**
     * @return array<string, int>
     */
    private static function localNotes(Document $document): array
    {
        $notes = [];
        foreach ($document->children as $child) {
            if ($child instanceof Footnote && $child->pos !== null) {
                $notes[$child->key] ??= $child->pos->startOffset;
            }
        }

        return $notes;
    }

    /**
     * @return list<array{0: \MarkupCarve\Carve\Ast\Node, 1: string, 2: bool}>
     */
    private static function children(AstNode $node, string $path, bool $inSnippet): array
    {
        $children = [];
        foreach (get_object_vars($node) as $key => $value) {
            if ($value instanceof AstNode) {
                $children[] = [$value, $path . '/' . $key, $inSnippet];

                continue;
            }
            if (!is_array($value)) {
                continue;
            }
            foreach ($value as $index => $child) {
                if (is_int($index) && $child instanceof AstNode) {
                    $children[] = [$child, $path . '/' . $key . '/' . $index, $inSnippet];
                }
            }
        }

        return $children;
    }

    /**
     * @param \MarkupCarve\Carve\Node $document The authored, resolved document, with includes already expanded if enabled.
     *
     * @throws \LogicException
     *
     * @return array<string, true> Definition file and start offset.
     */
    public static function used(Node $document): array
    {
        $copy = Extensions::copy($document);
        Expander::expand($copy, false);
        $resolution = Resolver::resolve($copy, null, Options::from([], ['parse', 'resolve']), true);
        $facts = $resolution->facts ?? throw new LogicException('Footnote lint resolution has no facts');
        $used = [];
        foreach ($facts->noteMarks as $index) {
            $definition = $facts->nodes[$index]->noteDefinition;
            if ($definition !== null && $definition->start >= 0) {
                $used[($definition->file ?? '') . "\0" . $definition->start] = true;
            }
        }

        return $used;
    }
}

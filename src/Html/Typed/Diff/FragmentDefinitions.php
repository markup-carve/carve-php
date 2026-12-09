<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Citation;
use MarkupCarve\Carve\Ast\Generated\CitationDefinition;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;

/**
 * The definitions of one diff tree, indexed once so each fragment carries only those it names.
 *
 * The renderer finds a definition by its key (a snippet by its name) and every definition writes nothing in place,
 * so a definition no node of the fragment names cannot change the fragment's HTML.
 *
 * @internal
 */
final class FragmentDefinitions
{
    /**
     * The definitions in tree order.
     *
     * @var list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private array $definitions = [];

    /**
     * Definition positions by key or snippet name.
     *
     * @var array<string, list<int>>
     */
    private array $byName = [];

    /**
     * Names referenced inside each definition, by position.
     *
     * @var array<int, array<string, true>>
     */
    private array $inner = [];

    public function __construct(Document $doc)
    {
        foreach ($doc->children as $child) {
            $name = self::definitionName($child);
            if ($name === null || !$child instanceof Node) {
                continue;
            }
            $at = count($this->definitions);
            $this->definitions[] = $child;
            $this->byName[$name][] = $at;
            $this->inner[$at] = self::names($child);
        }
    }

    /**
     * All definitions, in tree order.
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * The definitions a fragment holding this node needs, in tree order: those of every name it references, closed
     * over the names those definitions reference in turn.
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function for(Node $node): array
    {
        if ($this->definitions === []) {
            return [];
        }
        $picked = [];
        $seen = [];
        $queue = array_keys(self::names($node));
        while ($queue !== []) {
            $name = (string)array_pop($queue);
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            foreach ($this->byName[$name] ?? [] as $at) {
                $picked[$at] = true;
                array_push($queue, ...array_keys($this->inner[$at]));
            }
        }
        ksort($picked);
        $out = [];
        foreach ($picked as $at => $_) {
            $out[] = $this->definitions[$at];
        }

        return $out;
    }

    private static function definitionName(BlockContent $node): ?string
    {
        return match (true) {
            $node instanceof LinkReferenceDefinition, $node instanceof Footnote, $node instanceof AbbreviationDef,
            $node instanceof CitationDefinition => $node->key,
            $node instanceof SnippetDefinition => $node->name,
            default => null,
        };
    }

    /**
     * Every key or snippet name a subtree references or defines; a superset of the references is harmless.
     *
     * @return array<string, true>
     */
    private static function names(Node $tree): array
    {
        $names = [];
        foreach ((new NodeWalker($tree))->walk() as $node) {
            $name = match (true) {
                $node instanceof Link, $node instanceof Image => $node->key,
                $node instanceof FootnoteRef, $node instanceof Abbreviation, $node instanceof Citation,
                $node instanceof Xref => $node->key,
                $node instanceof SnippetUse => $node->name,
                $node instanceof BlockContent => self::definitionName($node),
                default => null,
            };
            if ($name !== null) {
                $names[$name] = true;
            }
        }

        return $names;
    }
}

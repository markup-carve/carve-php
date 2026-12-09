<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Snippet\Limits;

/**
 * The footnote definitions the note marks of snippet copies use (C2-N-092, C2-H-087), read from the readonly tree
 * without expanding it: a use is followed into the first definition of its name, whose marks resolve in the
 * definition's file.
 *
 * @internal
 */
final class SnippetFootnotes
{
    private SnippetTree $tree;

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\SnippetDefinition>
     */
    private array $registry;

    /**
     * @var array<string, list<\MarkupCarve\Carve\Ast\Generated\IncludeNode>>
     */
    private array $scopes;

    /**
     * C2-B-085: the first definition of each key among the document's blocks.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\Footnote>
     */
    private array $notes = [];

    /**
     * The first definition of each key among the blocks of each expanded include, by include (C2-N-053).
     *
     * @var array<int, array<string, \MarkupCarve\Carve\Ast\Generated\Footnote>>
     */
    private array $includeNotes = [];

    /**
     * @var array<string, true> Definition file and start offset.
     */
    private array $used = [];

    /**
     * The document's definitions a mark used, whose marks are read once each.
     *
     * @var list<\MarkupCarve\Carve\Ast\Generated\Footnote>
     */
    private array $queue = [];

    /**
     * @var array<int, true>
     */
    private array $queued = [];

    /**
     * The definitions being followed, by object id (C2-N-093: a use inside its own copy is refused).
     *
     * @var array<int, true>
     */
    private array $stack = [];

    /**
     * The most depth left with which each definition was followed: a copy reached with no more depth left reads
     * no mark the earlier one did not.
     *
     * @var array<int, int>
     */
    private array $followed = [];

    private function __construct(Document $document)
    {
        $this->tree = new SnippetTree($document);
        $this->registry = $this->tree->registry();
        $this->scopes = $this->tree->scopes();
        foreach ($document->children as $child) {
            if ($child instanceof Footnote) {
                $this->notes[$child->key] ??= $child;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $document The parsed document, includes expanded if enabled.
     *
     * @return array<string, true> Definition file and start offset.
     */
    public static function used(Document $document): array
    {
        $walk = new self($document);
        foreach ($document->children as $child) {
            if (!$child instanceof Footnote) {
                $walk->walk([$child], []);
            }
        }
        for ($i = 0; isset($walk->queue[$i]); $i++) {
            $walk->walk($walk->queue[$i]->children, []);
        }

        return $walk->used;
    }

    /**
     * The marks below `$nodes`, which stand in the expanded includes `$scope` (outermost first).
     *
     * @param array<object> $nodes
     * @param list<\MarkupCarve\Carve\Ast\Generated\IncludeNode> $scope
     */
    private function walk(array $nodes, array $scope): void
    {
        $pending = [];
        foreach (array_reverse($nodes) as $node) {
            if ($node instanceof Node) {
                $pending[] = [$node, $scope];
            }
        }
        while ($pending !== []) {
            [$node, $at] = array_pop($pending);
            if ($node instanceof FootnoteRef) {
                $this->mark($node->key, $at);

                continue;
            }
            if ($node instanceof SnippetUse) {
                $this->follow($node->name);

                continue;
            }
            if ($node instanceof SnippetDefinition) {
                continue;
            }
            if ($node instanceof IncludeNode && $node->children !== null) {
                $inner = $node->file === null ? $at : [...$at, $node];
                foreach (array_reverse($node->children) as $child) {
                    if ($child instanceof Node) {
                        $pending[] = [$child, $inner];
                    }
                }

                continue;
            }
            $kids = $this->kids($node);
            for ($k = count($kids) - 1; $k >= 0; $k--) {
                $pending[] = [$kids[$k], $at];
            }
        }
    }

    /**
     * The nodes a resolution walk enters below `$node`: an extension no renderer is registered for shows its fallback,
     * a claimed fence its content and the caption of its code block (C2-X-032).
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function kids(Node $node): array
    {
        $lists = $this->tree->lists($node);
        if ($node instanceof BlockExtension || ($node instanceof InlineExtension && $node->fallback !== null)) {
            $caption = $node instanceof BlockExtension ? $this->fenceCaption($node) : null;
            if ($caption === null) {
                $lists = [$node->fallback ?? []];
            } else {
                $lists = [$node->children, ...array_values($node->slots->items ?? []), [$caption]];
            }
        }
        $out = [];
        foreach ($lists as $list) {
            foreach ($list as $kid) {
                if ($kid instanceof Node) {
                    $out[] = $kid;
                }
            }
        }

        return $out;
    }

    /**
     * The caption of the one code block a claimed fence falls back to.
     */
    private function fenceCaption(BlockExtension $node): ?Node
    {
        $fallback = $node->fallback;
        $code = count($fallback) === 1 ? $fallback[0] : null;
        if (!$code instanceof CodeBlock || $code->caption === null) {
            return null;
        }
        $fence = $node->source === null
            ? $node->children === [] && $node->slots === null
            : $node->source->form === BlockExtensionForm::Fence;

        return $fence ? $code->caption : null;
    }

    /**
     * Follows a use into its definition, unless it is unresolved, closes a cycle or passes the depth limit.
     */
    private function follow(string $name): void
    {
        $definition = $this->registry[$name] ?? null;
        if ($definition === null) {
            return;
        }
        $id = spl_object_id($definition);
        $left = Limits::DEPTH - count($this->stack) - 1;
        if (isset($this->stack[$id]) || $left < 0 || ($this->followed[$id] ?? -1) >= $left) {
            return;
        }
        $this->followed[$id] = $left;
        $this->stack[$id] = true;
        $this->walk($definition->children, $this->scopes[$name] ?? []);
        unset($this->stack[$id]);
    }

    /**
     * C2-N-053, C2-N-055: a mark resolves in the innermost include that defines its key, then in the document.
     *
     * @param string $key
     * @param list<\MarkupCarve\Carve\Ast\Generated\IncludeNode> $scope
     */
    private function mark(string $key, array $scope): void
    {
        for ($i = count($scope) - 1; $i >= 0; $i--) {
            $definition = $this->includeNotes($scope[$i])[$key] ?? null;
            if ($definition !== null) {
                $this->use($definition, (string)$scope[$i]->file);

                return;
            }
        }
        $definition = $this->notes[$key] ?? null;
        if ($definition === null) {
            return;
        }
        $this->use($definition, '');
        $id = spl_object_id($definition);
        if (!isset($this->queued[$id])) {
            $this->queued[$id] = true;
            $this->queue[] = $definition;
        }
    }

    private function use(Footnote $definition, string $file): void
    {
        $start = $definition->pos?->startOffset;
        if ($start !== null && $start >= 0) {
            $this->used[$file . "\0" . $start] = true;
        }
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\Generated\Footnote>
     */
    private function includeNotes(IncludeNode $include): array
    {
        $id = spl_object_id($include);
        if (!isset($this->includeNotes[$id])) {
            $this->includeNotes[$id] = [];
            foreach ($include->children ?? [] as $child) {
                if ($child instanceof Footnote) {
                    $this->includeNotes[$id][$child->key] ??= $child;
                }
            }
        }

        return $this->includeNotes[$id];
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownTargets;
use MarkupCarve\Carve\Html\Typed\TypedViewOrigins;

/**
 * The footnote definitions the note marks of snippet copies use (C2-N-092, C2-H-087): the marks of the expanded view,
 * the copies placed and refused within the budgets as the engine expands them, each copy's marks resolved in its
 * definition's file.
 *
 * @internal
 */
final class SnippetFootnotes
{
    /**
     * The expanded includes around the first definition of each name, outermost first.
     *
     * @var array<string, list<\MarkupCarve\Carve\Ast\Node\IncludeNode>>
     */
    private array $scopes;

    private TypedViewOrigins $origins;

    private SnippetTree $tree;

    /**
     * C2-B-085: the first definition of each key among the document's blocks.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private array $notes = [];

    /**
     * The first definition of each key among the blocks of each expanded include, by include (C2-N-053).
     *
     * @var array<int, array<string, \MarkupCarve\Carve\Ast\Node\Footnote>>
     */
    private array $includeNotes = [];

    /**
     * @var array<string, true> Definition file and start offset.
     */
    private array $used = [];

    /**
     * The definitions a mark used with the expanded includes around each, whose marks are read once each.
     *
     * @var list<array{\MarkupCarve\Carve\Ast\Node\Footnote, list<\MarkupCarve\Carve\Ast\Node\IncludeNode>}>
     */
    private array $queue = [];

    /**
     * @var array<int, true>
     */
    private array $queued = [];

    private function __construct(Document $document)
    {
        $this->tree = new SnippetTree($document);
        $this->tree->registry();
        $this->scopes = $this->tree->scopes();
        $this->origins = new TypedViewOrigins();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $document The parsed document, includes expanded if enabled.
     *
     * @return array<string, true> Definition file and start offset.
     */
    public static function used(Document $document): array
    {
        $walk = new self($document);
        $refs = new TypedMarkdownCopyRefs($document, Options::from([], ['parse', 'resolve']));
        $expander = new TypedMarkdownSnippets($document, $refs);
        $refs->targets = new TypedMarkdownTargets($expander, $document);
        $view = $expander->expandWithOrigins($document, $walk->origins);
        $files = $expander->copyFiles();
        foreach ($walk->scopes as $name => $scope) {
            $walk->scopes[$name] = array_map($files->placed(...), $scope);
        }
        $walk->notes = $walk->firstNotes($view->children);
        $walk->walk($view->children, []);
        for ($i = 0; isset($walk->queue[$i]); $i++) {
            [$note, $scope] = $walk->queue[$i];
            $walk->walk($note->children, $scope);
        }

        return $walk->used;
    }

    /**
     * The marks below `$nodes`, which stand in the expanded includes `$scope` (outermost first).
     *
     * @param array<object> $nodes
     * @param list<\MarkupCarve\Carve\Ast\Node\IncludeNode> $scope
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
            $origin = $this->origins->originOf($node);
            if ($origin !== null) {
                $at = $this->scopes[$origin->name] ?? [];
            }
            if ($node instanceof FootnoteRef) {
                $this->mark($node->key, $at);

                continue;
            }
            if ($node instanceof SnippetDefinition || $node instanceof Footnote) {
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
     * C2-N-053, C2-N-055: a mark resolves in the innermost include that defines its key, then in the document.
     *
     * @param string $key
     * @param list<\MarkupCarve\Carve\Ast\Node\IncludeNode> $scope
     */
    private function mark(string $key, array $scope): void
    {
        for ($i = count($scope) - 1; $i >= 0; $i--) {
            $definition = $this->includeNotes($scope[$i])[$key] ?? null;
            if ($definition !== null) {
                $this->use($definition, (string)$scope[$i]->file, array_slice($scope, 0, $i + 1));

                return;
            }
        }
        $definition = $this->notes[$key] ?? null;
        if ($definition !== null) {
            $this->use($definition, '', []);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Footnote $definition
     * @param string $file
     * @param list<\MarkupCarve\Carve\Ast\Node\IncludeNode> $scope The expanded includes around the definition.
     */
    private function use(Footnote $definition, string $file, array $scope): void
    {
        $id = spl_object_id($definition);
        if (isset($this->queued[$id])) {
            return;
        }
        $this->queued[$id] = true;
        $this->queue[] = [$definition, $scope];
        $start = $definition->pos?->startOffset;
        if ($start !== null && $start >= 0) {
            $this->used[$file . "\0" . $start] = true;
        }
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private function includeNotes(IncludeNode $include): array
    {
        $id = spl_object_id($include);

        return $this->includeNotes[$id] ??= $this->firstNotes($include->children ?? []);
    }

    /**
     * @param array<object> $children
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private function firstNotes(array $children): array
    {
        $notes = [];
        foreach ($children as $child) {
            if ($child instanceof Footnote) {
                $notes[$child->key] ??= $child;
            }
        }

        return $notes;
    }
}

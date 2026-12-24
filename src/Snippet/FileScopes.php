<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Writer\ReadbackScope;

/**
 * The definitions that the source of a copied claim is read with, for each file of an expanded tree.
 *
 * @internal
 */
final class FileScopes
{
    /**
     * The scope of each file, by the object id of its include, 0 for the document.
     *
     * @var array<int, \MarkupCarve\Carve\Writer\ReadbackScope>
     */
    private array $scopes = [];

    /**
     * The include around each expanded include that stands in another file, by object id.
     *
     * @var array<int, \MarkupCarve\Carve\Node>|null
     */
    private ?array $around = null;

    /**
     * The nodes still to walk, each with the include it stands in.
     *
     * @var array<int, array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node|null}>
     */
    private array $pending = [];

    private ?Node $file = null;

    public function __construct(private readonly Node $doc)
    {
    }

    /**
     * C2-N-054, C2-N-055: the definitions of the file of `$include`, then those of each file further out.
     */
    public function of(?Node $include): ReadbackScope
    {
        if ($include === null) {
            return $this->scopes[0] ??= $this->within($this->doc, new ReadbackScope([], [], false));
        }
        $this->around ??= $this->includes();
        $id = spl_object_id($include);

        return $this->scopes[$id] ??= $this->within($include, $this->of($this->around[$id] ?? null));
    }

    /**
     * The definitions of `$file` over `$outer`, or `$outer` itself for a file without any.
     */
    private function within(Node $file, ReadbackScope $outer): ReadbackScope
    {
        $linkKeys = [];
        $abbreviations = [];
        foreach ($file->children ?? [] as $node) {
            $key = PlainText::str($node->f['key'] ?? '');
            if ($node->kind === NodeType::LinkReferenceDefinition) {
                $linkKeys[$key] = true;
            } elseif ($node->kind === NodeType::AbbreviationDef) {
                $abbreviations[$key] ??= PlainText::str($node->f['expansion'] ?? '');
            }
        }

        return $linkKeys === [] && $abbreviations === []
            ? $outer : new ReadbackScope($linkKeys + $outer->linkKeys, $abbreviations + $outer->abbreviations, false);
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Node>
     */
    private function includes(): array
    {
        $around = [];
        $this->queue([$this->doc]);
        while (($next = $this->next()) !== null) {
            [$node, $file] = $next;
            $isInclude = $node->kind === NodeType::IncludeNode;
            if ($isInclude && $file !== null) {
                $around[spl_object_id($node)] = $file;
            }
            $this->file = $isInclude ? $node : $file;
            Expander::eachList($node, $this->queue(...));
        }

        return $around;
    }

    /**
     * @return array{\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node|null}|null
     */
    private function next(): ?array
    {
        return array_pop($this->pending);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $nodes
     */
    private function queue(array $nodes): void
    {
        foreach ($nodes as $child) {
            $this->pending[] = [$child, $this->file];
        }
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use function is_bool;
use function is_int;
use function is_string;
use function strlen;

/**
 * Resolution methods for the mutable tree.
 *
 * @internal
 */
trait MutableDefinitions
{
    /**
     * C2-B-085: the first definition of a key wins.
     *
     * @return void
     */
    private function collectDefinitions(): void
    {
        foreach ($this->doc->children ?? [] as $child) {
            $key = $child->f['key'] ?? null;
            if (!is_string($key)) {
                continue;
            }
            if ($child->kind === NodeType::LinkReferenceDefinition) {
                $first = $this->linkDefs[$key] ??= $child;
            } elseif ($child->kind === NodeType::Footnote) {
                $first = $this->footnoteDefs[$key] ??= $child;
            } elseif ($child->kind === NodeType::AbbreviationDef) {
                $first = $this->abbrDefs[$key] ??= $child;
            } else {
                continue;
            }
            if ($first !== $child) {
                [$start, $end] = $this->duplicateRange($child, null);
                $this->findings?->add(
                    self::DUPLICATE[$child->type],
                    $child,
                    start: $start,
                    end: $end,
                    message: self::duplicateMessage($child, $key),
                );
            }
        }
        if ($this->doc->includeSources !== [] || $this->source === null) {
            $this->collectIncludedDefinitions();
        }
    }

    /**
     * Whether the parsed document may hold a snippet definition: the parse says so unless an extension may have added one.
     *
     * @param string $s
     *
     * @return bool
     */
    private function mayHoldDefinition(string $s): bool
    {
        $parsed = $this->o->extensions === [] ? $this->doc->layout['parsedSnippetDefinition'] ?? null : null;

        return is_bool($parsed) ? $parsed : str_contains($s, '{$');
    }

    /**
     * C2-N-090: a later snippet definition of a name stays, renders nothing and reports at its `$` and name.
     *
     * @return void
     */
    private function duplicateSnippets(): void
    {
        SnippetExpander::registry($this->doc, function (Node $node): void {
            $name = is_string($node->f['name'] ?? null) ? $node->f['name'] : '';
            $start = $node->start;
            $this->findings?->add(
                'duplicate-snippet',
                $node,
                $node->file,
                $start < 0 ? -1 : $start + 1,
                $start < 0 ? -1 : $start + 2 + strlen($name),
                Message::fill('duplicate-snippet', ['name' => $name]),
            );
        });
    }

    /**
     * C2-N-053, C2-N-055: each expansion is a separate definition scope, even when two includes read one file.
     *
     * @return void
     */
    private function collectIncludedDefinitions(): void
    {
        $stack = [[$this->doc, 0]];
        while ($stack !== []) {
            [$node, $scope] = array_pop($stack);
            $origin = $node->layout['snippetOriginScope'] ?? null;
            if (is_int($origin)) {
                $scope = $origin;
            }
            $this->nodeScope[spl_object_id($node)] = $scope;
            $file = $node->f['file'] ?? null;
            if ($node->kind === NodeType::IncludeNode && $node->children !== null && is_string($file)) {
                $inside = spl_object_id($node);
                $this->scopeParent[$inside] = $scope;
                $this->collectIncludedDefinition($node->children, $inside, $file);
                $scope = $inside;
            }
            foreach (array_reverse(Walk::kids($node, $this->walkView)) as $child) {
                $stack[] = [$child, $scope];
            }
        }
        if ($this->scopeParent !== []) {
            (new TitleCopies())->scope($this->doc, $this->nodeScope);
        }
    }

    /**
     * C2-B-085 within one expansion: each include is a parse of its own, so a file included twice repeats no definition.
     *
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param int $scope
     * @param string $file
     *
     * @return void
     */
    private function collectIncludedDefinition(array $children, int $scope, string $file): void
    {
        $seen = [];
        foreach ($children as $child) {
            $key = $child->f['key'] ?? null;
            if (!is_string($key) || !isset(self::DUPLICATE[$child->type])) {
                continue;
            }
            if (isset($seen[$child->type][$key])) {
                [$start, $end] = $this->duplicateRange($child, $file);
                $this->findings?->add(self::DUPLICATE[$child->type], $child, $file, $start, $end, self::duplicateMessage($child, $key));

                continue;
            }
            $seen[$child->type][$key] = true;
            match ($child->kind) {
                NodeType::LinkReferenceDefinition => $this->includeLinkDefs[$scope][$key] ??= $child,
                NodeType::Footnote => $this->includeFootnoteDefs[$scope][$key] ??= $child,
                default => $this->includeAbbrDefs[$scope][$key] ??= $child,
            };
        }
    }
}

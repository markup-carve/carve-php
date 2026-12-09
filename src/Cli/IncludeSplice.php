<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Node;

/**
 * The tree `flatten` writes: each expanded include replaced by the blocks it expanded to.
 *
 * @internal
 */
final class IncludeSplice
{
    /**
     * @param array<string, string> $sources The text of each included file, by id.
     */
    public function __construct(private array $sources)
    {
    }

    public function document(Document $doc): Document
    {
        return (new ChildListRewriter($this->spliced(...)))->document($doc);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function spliced(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!$node instanceof IncludeNode) {
                $out[] = $node;

                continue;
            }
            foreach ($this->spliced($this->children($node)) as $k => $expanded) {
                if ($k !== 0 || !$this->leadingMetadata($expanded)) {
                    $out[] = $expanded;
                }
            }
        }

        return $out;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function children(IncludeNode $node): array
    {
        $out = [];
        foreach ($node->children ?? [] as $child) {
            if ($child instanceof Node) {
                $out[] = $child;
            }
        }

        return $out;
    }

    /**
     * C2-T-047: only the leading metadata block of the included file goes; later metadata blocks stay.
     */
    private function leadingMetadata(Node $node): bool
    {
        if (!$node instanceof Frontmatter) {
            return false;
        }
        $bom = str_starts_with($this->sources[$node->pos->file ?? ''] ?? '', "\u{FEFF}") ? 3 : 0;

        return $node->pos?->startOffset === $bom;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use function is_string;

/**
 * The link reference keys each file of a document defines; the inline pass of each included file sees its own.
 *
 * @internal
 */
final class LinkKeysByFile
{
    /**
     * @return array<string, array<string, true>>
     */
    public function of(Node $doc): array
    {
        $byFile = [];
        $stack = [$doc];
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node->kind === NodeType::LinkReferenceDefinition && is_string($node->f['key'] ?? null)) {
                $byFile[$node->file ?? ''][Chars::fold($node->f['key'])] = true;
            }
            foreach ($node->children ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return $byFile;
    }
}

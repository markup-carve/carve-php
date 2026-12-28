<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * The `generatedId` of each heading of an imported tree, in tree order.
 *
 * @internal
 */
final class ResolvedHeadingIds
{
    /**
     * @param string $tree The document as tree JSON.
     *
     * @return list<string|null>
     */
    public function of(string $tree): array
    {
        $doc = TreeDecoder::json($tree);
        if ($doc === null) {
            return [];
        }
        Resolver::resolve($doc, null, EngineOptions::from([], ['parse', 'resolve']));
        $generated = [];
        $pending = [$doc];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->type === 'heading') {
                $id = $node->f['generatedId'] ?? null;
                $generated[] = is_string($id) ? $id : null;
            }
            array_push($pending, ...array_reverse($node->children ?? []));
        }

        return $generated;
    }
}

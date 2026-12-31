<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;
use function is_int;
use function is_string;

/**
 * C2-N-092: a snippet copy names the include that holds its definition by object id. A document transform that edits a
 * node inside an include gives the view another include node, which the copies then have to name.
 *
 * @internal
 */
final class CopyScopes
{
    /**
     * @var string
     */
    private const SCOPE = 'snippetOriginScope';

    public function follow(Node $before, Node $after): void
    {
        [$includes, $copies] = $this->read($after);
        if ($copies === []) {
            return;
        }
        $renamed = [];
        foreach ($this->read($before)[0] as $place => $nodes) {
            foreach ($nodes as $at => $node) {
                if (isset($includes[$place][$at])) {
                    $renamed[spl_object_id($node)] ??= spl_object_id($includes[$place][$at]);
                }
            }
        }
        foreach ($copies as $copy) {
            $scope = $copy->layout[self::SCOPE];
            $copy->layout[self::SCOPE] = is_int($scope) ? $renamed[$scope] ?? $scope : $scope;
        }
    }

    /**
     * @return array{array<string, list<\MarkupCarve\Carve\Node>>, list<\MarkupCarve\Carve\Node>} The expanded includes by
     *   place and then by file, since a tree may hold no places, and the nodes of copies that name their include.
     */
    private function read(Node $doc): array
    {
        $places = [];
        $files = [];
        $copies = [];
        $stack = [$doc];
        while ($stack !== []) {
            $node = array_pop($stack);
            $file = $node->f['file'] ?? null;
            if ($node->kind === NodeType::IncludeNode && is_string($file)) {
                $places['at ' . $node->start . ':' . $node->end . ':' . $node->file . ':' . $file][] = $node;
                $files['of ' . $file][] = $node;
            }
            if (is_int($node->layout[self::SCOPE] ?? null)) {
                $copies[] = $node;
            }
            array_push($stack, ...array_reverse(Walk::allKids($node)));
        }

        return [$places + $files, $copies];
    }
}

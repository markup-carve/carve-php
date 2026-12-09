<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\IncludeSite;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Diagnostics\TypedDiagnostic;
use MarkupCarve\Carve\Diagnostics\TypedNodePaths;
use MarkupCarve\Carve\Generated\Tables;
use WeakMap;

/**
 * `extension-fallback-rendered` for each refused claim (C2-X-050), at its core node where the claim pass left it: the
 * engine refuses a claim inside a claimed node in that node's slots, never in a fallback, which holds copies.
 *
 * @internal
 */
final class RefusedClaimReport
{
    /**
     * @param list<\MarkupCarve\Carve\Extension\RefusedClaim> $refused
     * @param \MarkupCarve\Carve\Ast\Node $claimed The tree the claim pass returned.
     * @param \MarkupCarve\Carve\Ast\Generated\Document $before The tree before the claims, for a node the claimed tree
     *   does not hold.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function entries(array $refused, Node $claimed, Document $before): array
    {
        $located = $this->ordered($this->located($refused, $claimed, $before), $claimed);
        $code = DiagnosticCode::ExtensionFallbackRendered;
        [$severity, $channel] = Tables::DIAGNOSTICS[$code->value];
        $out = [];
        foreach ($located as $place) {
            $pos = property_exists($place->claim->node, 'pos') ? $place->claim->node->pos : null;
            $file = $pos instanceof Position ? $pos->file : null;
            $out[] = (new TypedDiagnostic(
                $code,
                Severity::from($severity),
                Channel::from($channel),
                'Invalid transform of ' . $place->claim->name . '; the core source node was retained',
                $place->path,
                $pos instanceof Position ? new ByteRange($pos->startOffset, $pos->endOffset) : null,
                $file,
                includedBy: $file === null ? null : $this->includeSites($place->root, $place->node),
            ))->toPublic();
        }

        return $out;
    }

    /**
     * Each refused node in the claimed tree, found in one walk of each tree. A claim below a refused node rebuilds it,
     * and then the node of its kind at its source range stands in: the n-th of those in the tree before the claims
     * takes the n-th in the claimed tree, so each copy of a file included twice keeps its own place.
     *
     * @param list<\MarkupCarve\Carve\Extension\RefusedClaim> $refused
     * @param \MarkupCarve\Carve\Ast\Generated\Document $before
     * @param \MarkupCarve\Carve\Ast\Node $claimed
     *
     * @return list<\MarkupCarve\Carve\Extension\RefusedClaimPlace>
     */
    private function located(array $refused, Node $claimed, Document $before): array
    {
        $match = $this->matcher($refused);
        [$after, $byKey] = $this->claimedPlaces($claimed, $match);
        $earlier = $this->earlierPlaces($before, $match);
        $located = [];
        foreach ($refused as $claim) {
            $node = $claim->node;
            $path = $after[$node] ?? null;
            if ($path !== null) {
                $located[] = new RefusedClaimPlace($claim, $path, $claimed, $node);

                continue;
            }
            [$earlierPath, $nth] = $earlier[$node] ?? [null, 0];
            $standIn = $byKey[$this->key($node) ?? "\0"][$nth] ?? null;
            $located[] = $standIn === null
                ? new RefusedClaimPlace($claim, $earlierPath, $before, $node)
                : new RefusedClaimPlace($claim, $standIn[0], $claimed, $standIn[1]);
        }

        return $located;
    }

    /**
     * Accepts a refused node, or any node of the kind and source range of one.
     *
     * @param list<\MarkupCarve\Carve\Extension\RefusedClaim> $refused
     *
     * @return \Closure(\MarkupCarve\Carve\Ast\Node): bool
     */
    private function matcher(array $refused): Closure
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true> $own */
        $own = new WeakMap();
        $keys = [];
        foreach ($refused as $claim) {
            $own[$claim->node] = true;
            $keys[$this->key($claim->node) ?? "\0"] = true;
        }

        return fn (Node $node): bool => isset($own[$node]) || isset($keys[$this->key($node) ?? '']);
    }

    /**
     * The first path of each matched node in the claimed tree outside fallbacks, and the matches by kind and range in
     * document order.
     *
     * @param \MarkupCarve\Carve\Ast\Node $claimed
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $match
     *
     * @return array{0: \WeakMap<\MarkupCarve\Carve\Ast\Node, string>,
     *   1: array<string, list<array{0: string, 1: \MarkupCarve\Carve\Ast\Node}>>}
     */
    private function claimedPlaces(Node $claimed, Closure $match): array
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string> $after */
        $after = new WeakMap();
        $byKey = [];
        foreach ((new TypedNodePaths($this->skips(...)))->occurrences($claimed, $match) as $path => $node) {
            $after[$node] ??= (string)$path;
            $byKey[$this->key($node) ?? ''][] = [(string)$path, $node];
        }

        return [$after, $byKey];
    }

    /**
     * Each matched node of the tree before the claims: its path and its ordinal among the nodes of its kind and range.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $before
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $match
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, array{0: string, 1: int}>
     */
    private function earlierPlaces(Document $before, Closure $match): WeakMap
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, array{0: string, 1: int}> $earlier */
        $earlier = new WeakMap();
        $counts = [];
        foreach ((new TypedNodePaths())->occurrences($before, $match) as $path => $node) {
            $key = $this->key($node) ?? '';
            $counts[$key] = ($counts[$key] ?? -1) + 1;
            $earlier[$node] ??= [(string)$path, $counts[$key]];
        }

        return $earlier;
    }

    /**
     * A node's kind and source range, which a node a claim rebuilt keeps.
     */
    private function key(Node $node): ?string
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? $node::class . "\0{$pos->file}\0{$pos->startOffset}\0{$pos->endOffset}" : null;
    }

    /**
     * The engine pass reports depth first, in the order of each node's slots; nodes the claimed tree lost come last.
     *
     * @param list<\MarkupCarve\Carve\Extension\RefusedClaimPlace> $located
     * @param \MarkupCarve\Carve\Ast\Node $claimed
     *
     * @return list<\MarkupCarve\Carve\Extension\RefusedClaimPlace>
     */
    private function ordered(array $located, Node $claimed): array
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, int> $index */
        $index = new WeakMap();
        $count = 0;
        foreach ((new NodeWalker($claimed))->walk() as $inside) {
            $index[$inside] ??= $count++;
        }
        $rank = static fn (RefusedClaimPlace $place): int => $place->root === $claimed ? $index[$place->node] ?? $count : $count;
        usort($located, static fn (RefusedClaimPlace $a, RefusedClaimPlace $b): int => $rank($a) <=> $rank($b));

        return $located;
    }

    private function skips(Node $node, string $slot): bool
    {
        return $slot === 'fallback';
    }

    /**
     * C2-T-020: the include sites from the top-level document inward.
     *
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param \MarkupCarve\Carve\Ast\Node $target
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\IncludeSite>|null
     */
    private function includeSites(Node $root, Node $target): ?array
    {
        $walker = new NodeWalker($root);
        $stack = [[$root, []]];
        while ($stack !== []) {
            [$node, $sites] = array_pop($stack);
            if ($node === $target) {
                return $sites === [] ? null : $sites;
            }
            if ($node instanceof IncludeNode && $node->pos !== null) {
                $sites = [...$sites, new IncludeSite($node->pos->file, new ByteRange($node->pos->startOffset, $node->pos->endOffset))];
            }
            foreach (array_reverse($walker->children($node)) as $child) {
                $stack[] = [$child, $sites];
            }
        }

        return null;
    }
}

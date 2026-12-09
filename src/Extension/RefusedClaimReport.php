<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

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
     * Each refused node where the claim pass left it (it names the node the tree keeps), found in one walk of the claimed
     * tree; one an enclosing claim did not keep stays at its place before the claims.
     *
     * @param list<\MarkupCarve\Carve\Extension\RefusedClaim> $refused
     * @param \MarkupCarve\Carve\Ast\Generated\Document $before
     * @param \MarkupCarve\Carve\Ast\Node $claimed
     *
     * @return list<\MarkupCarve\Carve\Extension\RefusedClaimPlace>
     */
    private function located(array $refused, Node $claimed, Document $before): array
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true> $own */
        $own = new WeakMap();
        foreach ($refused as $claim) {
            $own[$claim->node] = true;
        }
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string> $after */
        $after = new WeakMap();
        $match = static fn (Node $node): bool => isset($own[$node]);
        foreach ((new TypedNodePaths($this->skips(...)))->occurrences($claimed, $match) as $path => $node) {
            $after[$node] ??= (string)$path;
        }
        $lost = array_values(array_filter(
            array_map(static fn (RefusedClaim $claim): Node => $claim->node, $refused),
            static fn (Node $node): bool => !isset($after[$node]),
        ));
        $earlier = $lost === [] ? null : (new TypedNodePaths())->collect($before, $lost);
        $located = [];
        foreach ($refused as $claim) {
            $path = $after[$claim->node] ?? null;
            $located[] = $path !== null
                ? new RefusedClaimPlace($claim, $path, $claimed, $claim->node)
                : new RefusedClaimPlace($claim, $earlier[$claim->node] ?? null, $before, $claim->node);
        }

        return $located;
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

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
        // Refused nodes of one file included twice share their kind and range: the n-th of them takes the n-th match.
        $nodes = array_map(static fn (RefusedClaim $claim): Node => $claim->node, $refused);
        $earlier = (new TypedNodePaths())->collect($before, $nodes);
        $order = new TypedNodePaths();
        usort(
            $refused,
            static fn (RefusedClaim $a, RefusedClaim $b): int => $order->compare($earlier[$a->node] ?? '', $earlier[$b->node] ?? ''),
        );
        $seen = [];
        $located = [];
        foreach ($refused as $claim) {
            $pos = property_exists($claim->node, 'pos') ? $claim->node->pos : null;
            $key = $claim->node::class . ($pos instanceof Position ? "\0{$pos->file}\0{$pos->startOffset}\0{$pos->endOffset}" : '');
            $seen[$key] = ($seen[$key] ?? -1) + 1;
            $located[] = $this->place($claim, $claimed, $before, $seen[$key]);
        }
        // The engine pass reports depth first, in document order.
        usort($located, static fn (RefusedClaimPlace $a, RefusedClaimPlace $b): int => $order->compare($a->path ?? '', $b->path ?? ''));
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
                includedBy: $file === null ? null : $this->includeSites($place->root, $place->match),
            ))->toPublic();
        }

        return $out;
    }

    /**
     * The refused node in the claimed tree; a claim below it rebuilds it, and then the node of its kind at its source
     * range stands in for it; one the claimed tree does not hold keeps its place before the claims.
     */
    private function place(RefusedClaim $claim, Node $claimed, Document $before, int $nth): RefusedClaimPlace
    {
        $node = $claim->node;
        $same = static fn (Node $candidate): bool => $candidate === $node;
        $path = array_key_first((new TypedNodePaths($this->skips(...)))->occurrences($claimed, $same));
        if ($path !== null) {
            return new RefusedClaimPlace($claim, (string)$path, $claimed, $same);
        }
        $pos = property_exists($node, 'pos') ? $node->pos : null;
        if ($pos instanceof Position) {
            $range = static fn (Node $candidate): bool => $candidate::class === $node::class
                && property_exists($candidate, 'pos') && $candidate->pos == $pos;
            $found = (new TypedNodePaths($this->skips(...)))->occurrences($claimed, $range);
            $paths = array_keys($found);
            $path = $paths[$nth] ?? $paths[0] ?? null;
            if ($path !== null) {
                $standIn = $found[$path];

                return new RefusedClaimPlace($claim, (string)$path, $claimed, static fn (Node $candidate): bool => $candidate === $standIn);
            }
        }

        return new RefusedClaimPlace($claim, (new TypedNodePaths())->collect($before, [$node])[$node] ?? null, $before, $same);
    }

    private function skips(Node $node, string $slot): bool
    {
        return $slot === 'fallback';
    }

    /**
     * C2-T-020: the include sites from the top-level document inward.
     *
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $match
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\IncludeSite>|null
     */
    private function includeSites(Node $root, Closure $match): ?array
    {
        $walker = new NodeWalker($root);
        $stack = [[$root, []]];
        while ($stack !== []) {
            [$node, $sites] = array_pop($stack);
            if ($match($node)) {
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

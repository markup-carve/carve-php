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
        $code = DiagnosticCode::ExtensionFallbackRendered;
        [$severity, $channel] = Tables::DIAGNOSTICS[$code->value];
        $out = [];
        foreach ($refused as $claim) {
            $node = $claim->node;
            $pos = property_exists($node, 'pos') ? $node->pos : null;
            // A claim below the refused node rebuilds it: the node of its kind at its source range stands in for it.
            $match = static fn (Node $candidate): bool => $candidate === $node
                || $pos instanceof Position && $candidate::class === $node::class
                && property_exists($candidate, 'pos') && $candidate->pos == $pos;
            $root = $claimed;
            $path = array_key_first((new TypedNodePaths($this->skips(...)))->occurrences($claimed, $match));
            if ($path === null) {
                $root = $before;
                $path = (new TypedNodePaths())->collect($before, [$node])[$node] ?? null;
            }
            $file = $pos instanceof Position ? $pos->file : null;
            $out[] = (new TypedDiagnostic(
                $code,
                Severity::from($severity),
                Channel::from($channel),
                'Invalid transform of ' . $claim->name . '; the core source node was retained',
                $path === null ? null : (string)$path,
                $pos instanceof Position ? new ByteRange($pos->startOffset, $pos->endOffset) : null,
                $file,
                includedBy: $file === null ? null : $this->includeSites($root, $match),
            ))->toPublic();
        }

        return $out;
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

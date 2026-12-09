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
     * @param \MarkupCarve\Carve\Ast\Generated\Document $before The tree before the claims, for a node a later claim
     *   rebuilt.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function entries(array $refused, Node $claimed, Document $before): array
    {
        $nodes = array_map(static fn (RefusedClaim $claim): Node => $claim->node, $refused);
        $skips = static fn (Node $node, string $slot): bool => $slot === 'fallback';
        $paths = (new TypedNodePaths($skips))->collect($claimed, $nodes);
        $earlier = (new TypedNodePaths())->collect($before, $nodes);
        $code = DiagnosticCode::ExtensionFallbackRendered;
        [$severity, $channel] = Tables::DIAGNOSTICS[$code->value];
        $out = [];
        foreach ($refused as $claim) {
            $pos = property_exists($claim->node, 'pos') ? $claim->node->pos : null;
            $file = $pos instanceof Position ? $pos->file : null;
            $out[] = (new TypedDiagnostic(
                $code,
                Severity::from($severity),
                Channel::from($channel),
                'Invalid transform of ' . $claim->name . '; the core source node was retained',
                $paths[$claim->node] ?? $earlier[$claim->node] ?? null,
                $pos instanceof Position ? new ByteRange($pos->startOffset, $pos->endOffset) : null,
                $file,
                includedBy: $file === null ? null : $this->includeSites(isset($paths[$claim->node]) ? $claimed : $before, $claim->node),
            ))->toPublic();
        }

        return $out;
    }

    /**
     * C2-T-020: the include sites from the top-level document inward.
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

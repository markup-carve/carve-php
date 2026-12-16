<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\EditorTreeMap;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-138: on source, a writer loss also names the span of its node in the original parse.
 *
 * @internal
 */
final class FormatLossRanges
{
    private string $offsets = '';

    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\ByteRange|null>
     */
    private array $wanted = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * Equal subtrees share objects but keep their slot order. Save eight bytes per occurrence, without keeping
     * the original tree alive through the write or calling an extension a second time to recover its positions.
     */
    public function remember(Node $tree): void
    {
        EditorTreeMap::visit($tree, function (Node $node): void {
            $pos = $this->read->pos($node);
            $this->offsets .= pack('NN', $pos->startOffset ?? 1, $pos->endOffset ?? 0);
        });
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     * @param \MarkupCarve\Carve\Ast\Node|null $tree
     * @param \Closure(): \MarkupCarve\Carve\Ast\Node $positioned
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function locate(array $losses, ?Node $tree, Closure $positioned): array
    {
        foreach ($losses as $entry) {
            if ($entry->range !== null || $entry->path === null) {
                continue;
            }
            $path = $entry->path;
            while (!array_key_exists($path, $this->wanted)) {
                $this->wanted[$path] = null;
                if ($path === '') {
                    break;
                }
                $path = substr($path, 0, (int)strrpos($path, '/'));
            }
        }
        if ($this->wanted === []) {
            return $losses;
        }
        $tree ??= $positioned();
        $at = 0;
        EditorTreeMap::visit($tree, function (Node $node, string $path) use (&$at): void {
            if (array_key_exists($path, $this->wanted)) {
                $this->wanted[$path] = $this->range($node, $at);
            }
            $at += 8;
        });

        return array_map($this->located(...), $losses);
    }

    private function range(Node $node, int $at): ?ByteRange
    {
        if ($this->offsets === '') {
            $pos = $this->read->pos($node);

            return $pos === null ? null : new ByteRange($pos->startOffset, $pos->endOffset);
        }
        $pair = unpack('Nstart/Nend', $this->offsets, $at);
        assert(is_array($pair) && is_int($pair['start']) && is_int($pair['end']));

        return $pair['start'] > $pair['end'] ? null : new ByteRange($pair['start'], $pair['end']);
    }

    private function located(Diagnostic $entry): Diagnostic
    {
        if ($entry->range !== null || $entry->path === null) {
            return $entry;
        }
        $path = $entry->path;
        // A loss may name the node itself or a field below it. Keep the full field path on the entry.
        while (!isset($this->wanted[$path])) {
            $slash = strrpos($path, '/');
            if ($slash === false) {
                return $entry;
            }
            $path = substr($path, 0, $slash);
        }

        return new Diagnostic(
            $entry->code,
            $entry->severity,
            $entry->channel,
            $entry->message,
            $entry->path,
            $this->wanted[$path],
            $entry->file,
            $entry->foreignType,
            $entry->includedBy,
            $entry->sourceLine,
            $entry->fidelity,
            $entry->confidence,
        );
    }
}

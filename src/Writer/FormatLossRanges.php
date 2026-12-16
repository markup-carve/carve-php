<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\EditorTreeMap;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-138: on source, a writer loss also names the span of its node in the original parse.
 *
 * @internal
 */
final class FormatLossRanges
{
    private ?EditorTreeMap $nodes = null;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \Closure(): \MarkupCarve\Carve\Ast\Node\Document $parse
     */
    public function __construct(private readonly NodeRead $read, private readonly Closure $parse)
    {
    }

    public function locate(Diagnostic $entry): Diagnostic
    {
        if ($entry->range !== null || $entry->path === null) {
            return $entry;
        }
        $this->nodes ??= EditorTreeMap::of(($this->parse)());
        $path = $entry->path;
        // A loss may name the node itself or a field below it. Keep the full field path on the entry.
        while (($node = $this->nodes->at($path)) === null) {
            $slash = strrpos($path, '/');
            if ($slash === false) {
                return $entry;
            }
            $path = substr($path, 0, $slash);
        }
        $pos = $this->read->pos($node);
        if ($pos === null) {
            return $entry;
        }

        return new Diagnostic(
            $entry->code,
            $entry->severity,
            $entry->channel,
            $entry->message,
            $entry->path,
            new ByteRange($pos->startOffset, $pos->endOffset),
            $entry->file,
            $entry->foreignType,
            $entry->includedBy,
            $entry->sourceLine,
            $entry->fidelity,
            $entry->confidence,
        );
    }
}

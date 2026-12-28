<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * A write with what its source reads as, so that each step after it does not parse the source again.
 *
 * @internal
 */
final class ReadWrite
{
    private ?Document $source;

    public function __construct(public readonly WriteResult $result, ?Document $source = null)
    {
        $this->source = $source;
    }

    /**
     * The tree of the source, with positions.
     */
    public function source(): Document
    {
        return $this->source ??= (new ReadbackParse())->tree($this->result->source, true);
    }

    /**
     * The same source with the reports of `$result`.
     */
    public function reporting(WriteResult $result): self
    {
        return new self($result, $result->source === $this->result->source ? $this->source : null);
    }
}

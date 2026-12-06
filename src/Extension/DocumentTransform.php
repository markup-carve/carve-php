<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;

/**
 * A named host pass over a copy of the resolved render view (C2-X-053).
 */
final class DocumentTransform
{
    public readonly Closure $run;

    /**
     * @param string $name
     * @param \Closure $run `(Node): Node` on the engine view, or `(Document): Document` on the readonly view.
     */
    public function __construct(public readonly string $name, Closure $run)
    {
        $this->run = TypedCallbacks::documentTransform($run) ?? $run;
    }
}

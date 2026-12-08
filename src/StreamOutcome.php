<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

/**
 * The result of `Carve::tryRenderHtmlStreaming()`, with the cases of carve-js `StreamOutcome` and carve-rs.
 */
enum StreamOutcome: string
{
    /**
     * The sink received the complete HTML.
     */
    case Complete = 'complete';

    /**
     * The sink was not called and the caller renders the tree instead. This engine throws the refusal of `render()`
     * rather than return it.
     */
    case NeedsAst = 'needs-ast';
}

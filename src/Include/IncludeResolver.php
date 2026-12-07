<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * A host include resolver (C2-N-003, C2-N-012). Pass an instance, or a closure of the same shape, as the resolver of
 * the `includes` option.
 */
interface IncludeResolver
{
    /**
     * The text and a stable file id of the requested file, or a failure.
     */
    public function resolve(IncludeRequest $request): IncludeResponse;
}

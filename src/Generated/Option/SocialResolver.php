<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * C2-H-126: a host resolver of mention or tag URLs. Pass an instance, or a closure of the same shape, as
 * `resolveMention` or `resolveTag` of the `social` option.
 */
interface SocialResolver
{
    /**
     * The URL of the request, or null (or an empty string) for the inert span.
     */
    public function resolve(SocialRequest $request): ?string;
}

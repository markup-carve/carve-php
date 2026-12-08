<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;

/**
 * A host closure `(SocialRequest): ?string` as a social resolver.
 *
 * @internal
 */
final readonly class ClosureSocialResolver implements SocialResolver
{
    public function __construct(private Closure $callback)
    {
    }

    public function resolve(SocialRequest $request): ?string
    {
        $url = ($this->callback)($request);

        return is_string($url) ? $url : null;
    }
}

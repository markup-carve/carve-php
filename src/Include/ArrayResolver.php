<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use Closure;

/**
 * A typed host resolver as the expanders call it, with the request and the answer as arrays.
 *
 * @internal
 */
final readonly class ArrayResolver
{
    /**
     * @param \Closure $resolver From `IncludeRequest` to `IncludeResponse`.
     * @param \MarkupCarve\Carve\Include\ResolverBridge $bridge
     */
    public function __construct(private Closure $resolver, private ResolverBridge $bridge)
    {
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, string>
     */
    public function resolve(array $request): array
    {
        return $this->bridge->answer(($this->resolver)($this->bridge->request($request)));
    }
}

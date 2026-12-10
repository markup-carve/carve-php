<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * The engine's resolver call for `Social`: the request array carries the kind, so one method serves both resolvers.
 *
 * @internal
 */
final readonly class SocialEngineResolver
{
    public function __construct(private Social $social)
    {
    }

    /**
     * @param array{kind: string, name: string} $request
     */
    public function resolve(array $request): ?string
    {
        $kind = SocialKind::from($request['kind']);
        $resolver = $kind === SocialKind::Mention ? $this->social->resolveMention : $this->social->resolveTag;

        return $resolver?->resolve(new SocialRequest($kind, $request['name'], $this->social->context));
    }
}

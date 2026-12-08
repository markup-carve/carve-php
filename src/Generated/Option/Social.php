<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Options as LegacyOptions;

/**
 * Host social-link settings (C2-H-126). A resolver replaces the template of its pair; `context` reaches every
 * resolver request unchanged, and `new JsonValue('null')` is a present null.
 */
final readonly class Social
{
    public ?SocialResolver $resolveMention;

    public ?SocialResolver $resolveTag;

    public function __construct(
        public ?string $mentionUrl = null,
        public ?string $tagUrl = null,
        SocialResolver|Closure|null $resolveMention = null,
        SocialResolver|Closure|null $resolveTag = null,
        public ?JsonValue $context = null,
    ) {
        $this->resolveMention = $resolveMention instanceof Closure ? new ClosureSocialResolver($resolveMention) : $resolveMention;
        $this->resolveTag = $resolveTag instanceof Closure ? new ClosureSocialResolver($resolveTag) : $resolveTag;
        LegacyOptions::from(['social' => $this->toArray()]);
    }

    /**
     * @internal The engine's array form, whose resolvers take the request array.
     *
     * @return array{mentionUrl?: string, tagUrl?: string, resolveMention?: Closure, resolveTag?: Closure,
     *     context?: JsonValue}
     */
    public function toArray(): array
    {
        $out = [];
        if ($this->mentionUrl !== null) {
            $out['mentionUrl'] = $this->mentionUrl;
        }
        if ($this->tagUrl !== null) {
            $out['tagUrl'] = $this->tagUrl;
        }
        if ($this->resolveMention !== null) {
            $out['resolveMention'] = $this->resolveForEngine(...);
        }
        if ($this->resolveTag !== null) {
            $out['resolveTag'] = $this->resolveForEngine(...);
        }
        if ($this->context !== null) {
            $out['context'] = $this->context;
        }

        return $out;
    }

    /**
     * The engine's resolver call: the request array carries the kind, so one method serves both resolvers.
     *
     * @param array{kind: string, name: string} $request
     */
    private function resolveForEngine(array $request): ?string
    {
        $kind = SocialKind::from($request['kind']);
        $resolver = $kind === SocialKind::Mention ? $this->resolveMention : $this->resolveTag;

        return $resolver?->resolve(new SocialRequest($kind, $request['name'], $this->context));
    }
}

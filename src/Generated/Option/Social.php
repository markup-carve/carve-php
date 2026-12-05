<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Options as LegacyOptions;

/**
 * Host social-link settings (C2-H-126).
 *
 * @phpstan-import-type HostContextValue from SocialContext
 * @internal
 */
final readonly class Social
{
    public function __construct(
        public ?string $mentionUrl = null,
        public ?string $tagUrl = null,
        public ?Closure $resolveMention = null,
        public ?Closure $resolveTag = null,
        public ?SocialContext $context = null,
    ) {
        LegacyOptions::from(['social' => $this->toArray()]);
    }

    /**
     * @return array{mentionUrl?: string, tagUrl?: string, resolveMention?: Closure, resolveTag?: Closure,
     *     context?: HostContextValue}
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
            $out['resolveMention'] = $this->resolveMention;
        }
        if ($this->resolveTag !== null) {
            $out['resolveTag'] = $this->resolveTag;
        }
        if ($this->context !== null) {
            $out['context'] = $this->context->value;
        }

        return $out;
    }
}

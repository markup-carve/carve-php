<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Generated\OptionArrays;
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
        LegacyOptions::from(['social' => (new OptionArrays())->social($this)]);
    }
}

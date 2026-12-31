<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Html\RenderFacts;
use MarkupCarve\Carve\Include\IncludeReplay;

/**
 * Replay data owned by one fallback render. The claim pass takes its replay once;
 * include answers remain available until that render finishes, which reports its facts here.
 *
 * @internal
 */
final class EngineReplay
{
    public function __construct(
        private ?ClaimReplay $claims = null,
        public readonly ?IncludeReplay $includes = null,
        public readonly ?RenderFacts $facts = null,
    ) {
    }

    public function takeClaims(): ?ClaimReplay
    {
        $claims = $this->claims;
        $this->claims = null;

        return $claims;
    }
}

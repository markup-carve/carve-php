<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use Throwable;

/**
 * One transform call of a claim pass: the claim it got, and what it returned or why it failed.
 *
 * @internal
 */
final readonly class ClaimRecord
{
    public function __construct(
        public ClaimTransform $transform,
        public Claim $claim,
        public ?Node $result = null,
        public ?string $failure = null,
    ) {
    }

    /**
     * The record of calling the transform. C2-X-050: what the host code throws does not escape the engine.
     */
    public function called(): self
    {
        try {
            return new self($this->transform, $this->claim, $this->transform->transform($this->claim));
        } catch (Throwable $thrown) {
            return new self($this->transform, $this->claim, null, $thrown->getMessage());
        }
    }
}

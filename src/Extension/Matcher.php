<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * C2-X-005: what an extension claims, a core form and its source name (`::: name`, a fence language, `:name[...]`).
 */
final readonly class Matcher
{
    public function __construct(public ClaimForm $form, public string $name)
    {
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

final readonly class RuleSetting
{
    public function __construct(public LintRule $rule, public RuleState $state)
    {
    }
}

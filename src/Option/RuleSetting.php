<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

/**
 * One lint rule and its state, for `Rules`.
 */
final readonly class RuleSetting
{
    public function __construct(public LintRule $rule, public RuleState $state)
    {
    }
}

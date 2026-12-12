<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

final readonly class Rules
{
    /**
     * @var array<string, \MarkupCarve\Carve\Option\RuleState>
     */
    public array $byId;

    /**
     * @param list<\MarkupCarve\Carve\Option\RuleSetting> $settings
     */
    public function __construct(array $settings)
    {
        $byId = [];
        foreach ($settings as $setting) {
            $byId[$setting->rule->value] = $setting->state;
        }
        $this->byId = $byId;
    }
}

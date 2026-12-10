<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * What the data rules need for one set of active rules: the node types and fields they read, and the run plan.
 *
 * @internal
 */
final class ActiveRulePlan
{
    /**
     * @var array<string, true>
     */
    public readonly array $nodeTypes;

    /**
     * @var array{node: array<string, true>, item: array<string, true>} The fields every active rule reads.
     */
    private readonly array $fields;

    /**
     * @var array<string, array{node: array<string, true>, item: array<string, true>}>
     */
    private readonly array $fieldsByType;

    /**
     * @var array<string, array{0: list<array{0: bool, 1: list<string>}>, 1: list<list<string>>}>
     */
    private array $nodePlans = [];

    private ?DataRunPlan $run = null;

    public function __construct(private readonly DataRuleSet $set, Context $context)
    {
        [$this->nodeTypes, $this->fields, $this->fieldsByType] = DataRulePlan::nodeTypes($set->rules, $context);
    }

    /**
     * The node and item paths of a node type, split into their parts.
     *
     * @param string $type
     *
     * @return array{0: list<array{0: bool, 1: list<string>}>, 1: list<list<string>>} The node paths, then the item paths.
     */
    public function nodePlan(string $type): array
    {
        return $this->nodePlans[$type] ??= DataRulePlan::nodePlan($this->fieldsByType[$type] ?? $this->fields);
    }

    /**
     * The rules of each kind and the prefilters derived from them; `$context` has this plan's active rules.
     */
    public function run(Context $context): DataRunPlan
    {
        return $this->run ??= DataRulePlan::plan($this->set, $context);
    }
}

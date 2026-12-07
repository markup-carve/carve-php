<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The rules of each kind and the prefilters derived from them, for one set of active rules.
 *
 * @phpstan-import-type Rule from \MarkupCarve\Carve\Lint\DataRulePlan
 *
 * @internal
 */
final readonly class DataRunPlan
{
    /**
     * @param array{line: list<Rule>, block: list<Rule>, inline: list<Rule>} $byKind
     * @param array<string, array{
     *     leafs: array<string, true>|null, shapes: array<string, true>|null, texts: list<array{string, string, string}>
     * }> $lineFilters
     * @param list<array{string, array<mixed>|null, array<string, true>, array<string, true>}> $lookupDemand
     * @param array<string, bool> $lookupRules Whether each rule looks records up.
     * @param array{inline: array<string, list<Rule>>, block: array<string, list<Rule>>} $typedRules
     * @param array{inline: list<Rule>, block: list<Rule>} $untypedRules
     * @param list<array{id: string, parents: array<string, true>|null, itemOwners: array<string, true>|null}> $genericBlocks
     * @param array<int|string, true> $verbatimLeaves
     * @param array<string, array<string, true>|null> $typedBlockParents
     */
    public function __construct(
        public array $byKind,
        public array $lineFilters,
        public array $lookupDemand,
        public array $lookupRules,
        public array $typedRules,
        public array $untypedRules,
        public array $genericBlocks,
        public array $verbatimLeaves,
        public array $typedBlockParents,
    ) {
    }
}

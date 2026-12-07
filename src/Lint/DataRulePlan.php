<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The data rules of `spec/data/lint-rules.json` (C2-W-103) as the interpreter runs them: the rules loaded once per
 * process, their cheap prefilters, and the plan of a run for a set of active rules.
 *
 * @phpstan-type ByKind array{line: list<Rule>, block: list<Rule>, inline: list<Rule>}
 * @phpstan-type LineFilters array<string, array{
 *     leafs: array<string, true>|null, shapes: array<string, true>|null,
 *     texts: list<array{string, string, string}>
 * }>
 * @phpstan-type LookupDemand list<array{string, array<mixed>|null, array<string, true>, array<string, true>}>
 * @phpstan-type TypedRules array{inline: array<string, list<Rule>>, block: array<string, list<Rule>>}
 * @phpstan-type UntypedRules array{inline: list<Rule>, block: list<Rule>}
 * @phpstan-type GenericBlocks list<array{id: string, parents: array<string, true>|null, itemOwners: array<string, true>|null}>
 * @phpstan-type EarlyTerms list<array{string, string, mixed}>
 * @phpstan-type Rule array{
 *     id: string, over: string, verbatim: array<mixed>, types: array<mixed>|null, when: mixed,
 *     pre: array<mixed>, early: list<array{0: string, 1: string, 2: mixed}>, key: string,
 *     let?: mixed, each?: mixed,
 * } & array<string, mixed>
 *
 * @internal
 */
final class DataRulePlan
{
    private static function readsNode(mixed $expression): bool
    {
        if (!is_array($expression)) {
            return false;
        }
        foreach ($expression as $key => $value) {
            if (
                ($key === 'f' || $key === 'has' || $key === 'in')
                && is_string($value) && str_starts_with($value, 'node.')
            ) {
                return true;
            }
            if (self::readsNode($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $expression
     * @param array<string, true> $blocks
     * @param array<string, true> $inline
     */
    public static function lookupTypes(mixed $expression, array &$blocks, array &$inline): void
    {
        if (!is_array($expression)) {
            return;
        }
        $lookup = $expression['lookup'] ?? null;
        $over = is_array($lookup) ? ($lookup['over'] ?? null) : null;
        if ($over === 'block' || $over === 'inline') {
            $target = $over;
            // C2-W-150: a lookup that names no types reads every block or every inline node.
            foreach (is_array($lookup['types'] ?? null) ? $lookup['types'] : ['*'] as $type) {
                if (is_string($type)) {
                    if ($target === 'block') {
                        $blocks[$type] = true;
                    } else {
                        $inline[$type] = true;
                    }
                }
            }
        }
        foreach ($expression as $value) {
            self::lookupTypes($value, $blocks, $inline);
        }
    }

    private static function readsLookup(mixed $expression): bool
    {
        if (!is_array($expression)) {
            return false;
        }
        if (isset($expression['lookup'])) {
            return true;
        }
        foreach ($expression as $value) {
            if (self::readsLookup($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Rule> $rules
     * @param \MarkupCarve\Carve\Lint\Context $context
     *
     * @return array<string, array{node: array<string, true>, item: array<string, true>}>
     */
    private static function fieldsByNodeType(array $rules, Context $context): array
    {
        $byType = [];
        foreach ($rules as $rule) {
            if (!$context->activeRule($rule['id']) || !in_array($rule['over'], ['block', 'inline'], true)) {
                continue;
            }
            $local = ['node' => [], 'item' => []];
            self::gatherFields($rule, $local);
            foreach ($rule['types'] ?? [] as $nodeType) {
                if (is_string($nodeType)) {
                    $byType[$nodeType]['node'] = ($byType[$nodeType]['node'] ?? []) + $local['node'];
                    $byType[$nodeType]['item'] = ($byType[$nodeType]['item'] ?? []) + $local['item'];
                }
            }
        }

        return $byType;
    }

    /**
     * The ids of the active data rules, which decide every plan derived from the rule data.
     *
     * @param list<Rule> $rules
     * @param \MarkupCarve\Carve\Lint\Context $context
     */
    public static function activeKey(array $rules, Context $context): string
    {
        $key = '';
        foreach ($rules as $rule) {
            $key .= $context->activeRule($rule['id']) ? '1' : '0';
        }

        return $key;
    }

    /**
     * The node types the active rules read, the fields of every active rule, and the fields of each node type.
     *
     * @param list<Rule> $rules
     * @param \MarkupCarve\Carve\Lint\Context $context
     *
     * @return array{
     *     0: array<string, true>,
     *     1: array{node: array<string, true>, item: array<string, true>},
     *     2: array<string, array{node: array<string, true>, item: array<string, true>}>,
     * }
     */
    public static function nodeTypes(array $rules, Context $context): array
    {
        $types = [];
        $fields = ['node' => [], 'item' => []];
        $byType = self::fieldsByNodeType($rules, $context);
        foreach ($rules as $rule) {
            if ($context->activeRule($rule['id'])) {
                self::gatherFields($rule, $fields);
            }
            if (
                !in_array($rule['over'], ['block', 'inline'], true)
                || !$context->activeRule($rule['id']) || !self::readsNode($rule)
            ) {
                continue;
            }
            if ($rule['types'] === null) {
                $types['*'] = true;
            } else {
                foreach ($rule['types'] as $nodeType) {
                    if (is_string($nodeType)) {
                        $types[$nodeType] = true;
                    }
                }
            }
        }

        foreach ($rules as $rule) {
            if (!$context->activeRule($rule['id'])) {
                continue;
            }
            $blocks = [];
            $inline = [];
            self::lookupTypes($rule, $blocks, $inline);
            foreach (array_keys($blocks + $inline) as $type) {
                $types[$type] = true;
                $byType[$type] = $fields;
            }
        }

        return [$types, $fields, $byType];
    }

    /**
     * @param array<mixed> $expression
     * @param array{node: array<string, true>, item: array<string, true>} $fields
     */
    private static function gatherFields(array $expression, array &$fields): void
    {
        foreach ($expression as $key => $value) {
            if (($key === 'f' || $key === 'has' || $key === 'in' || $key === 'field') && is_string($value)) {
                foreach (['node', 'item'] as $owner) {
                    if (str_starts_with($value, $owner . '.')) {
                        $fields[$owner][substr($value, strlen($owner) + 1)] = true;
                    }
                }
            }
            if (is_array($value)) {
                self::gatherFields($value, $fields);
            }
        }
    }

    /**
     * The node and item paths of a set of fields, split into their parts.
     *
     * @param array{node: array<string, true>, item: array<string, true>} $fields
     *
     * @return array{0: list<array{0: bool, 1: list<string>}>, 1: list<list<string>>} The node paths, then the item paths.
     */
    public static function nodePlan(array $fields): array
    {
        // The children list is built first; a deeper copy such as `children.-1.attrs` then adds to its items.
        $plan = [];
        $children = false;
        foreach ($fields['node'] as $path => $_) {
            $path = (string)$path;
            if ($path === 'children' || str_starts_with($path, 'children.')) {
                $children = true;
            }
            if ($path !== 'children') {
                $plan[] = [false, explode('.', $path)];
            }
        }
        if ($children) {
            array_unshift($plan, [true, ['children']]);
        }
        $items = [];
        foreach ($fields['item'] as $itemPath => $_) {
            $items[] = explode('.', (string)$itemPath);
        }

        return [$plan, $items];
    }

    /**
     * @return array<string, true>|null
     */
    public static function requiredValues(mixed $when, string $field): ?array
    {
        if (!is_array($when)) {
            return null;
        }
        $terms = is_array($when['all'] ?? null) ? $when['all'] : [$when];
        foreach ($terms as $term) {
            $values = self::requiredValuesTerm($term, $field);
            if ($values !== null) {
                return $values;
            }
        }

        return null;
    }

    /**
     * @phpstan-return array<string, true>|null
     */
    private static function requiredValuesTerm(mixed $term, string $field): ?array
    {
        if (!is_array($term)) {
            return null;
        }
        if (is_array($term['all'] ?? null)) {
            $nested = self::requiredValues($term, $field);
            if ($nested !== null) {
                return $nested;
            }
        }
        foreach (['eq', 'in'] as $operator) {
            $out = self::requiredOperatorValues($term, $field, $operator);
            if ($out !== null) {
                return $out;
            }
        }

        return null;
    }

    /**
     * @phpstan-param array<mixed> $term
     *
     * @phpstan-return array<string, true>|null
     */
    private static function requiredOperatorValues(array $term, string $field, string $operator): ?array
    {
        $args = $term[$operator] ?? null;
        if (!is_array($args) || !is_array($args[0] ?? null) || ($args[0]['f'] ?? null) !== $field) {
            return null;
        }
        $values = $operator === 'eq' ? [$args[1] ?? null] : ($args[1] ?? null);
        if (!is_array($values)) {
            return null;
        }
        $out = [];
        foreach ($values as $value) {
            if (is_string($value)) {
                $out[$value] = true;
            }
        }

        return $out !== [] ? $out : null;
    }

    /**
     * The rules of each kind and the prefilters derived from them, for the active rules of a run.
     */
    public static function plan(DataRuleSet $set, Context $context): DataRunPlan
    {
        /** @var ByKind $byKind */
        $byKind = ['line' => [], 'block' => [], 'inline' => []];
        $lineFilters = [];
        foreach ($set->rules as $rule) {
            $over = $rule['over'];
            if (($over === 'line' || $over === 'block' || $over === 'inline') && $context->activeRule($rule['id'])) {
                $byKind[$over][] = $rule;
                if ($over === 'line') {
                    $lineFilters[$rule['id']] = [
                        'leafs' => self::requiredValues($rule['when'], 'leaf'),
                        'shapes' => self::requiredValues($rule['when'], 'shape'),
                        'texts' => self::requiredTexts($rule['when']),
                    ];
                }
            }
        }
        $lookupRules = [];
        $lookupDemand = [];
        foreach (array_merge($byKind['line'], $byKind['block'], $byKind['inline']) as $rule) {
            $blocks = [];
            $inline = [];
            self::lookupTypes($rule, $blocks, $inline);
            if ($blocks !== [] || $inline !== []) {
                $lookupDemand[] = [$rule['id'], $rule['over'] === 'line' ? null : $rule['types'], $blocks, $inline];
            }
            $lookupRules[$rule['id']] = self::readsLookup($rule);
        }
        [$typedRules, $untypedRules] = self::typedPlan($byKind);
        [, $typedBlockParents, $genericBlocks] = self::blockPlan($byKind['block']);
        $verbatimLeaves = [];
        foreach ($set->sets['verbatim_leaves'] ?? [] as $leaf) {
            $verbatimLeaves[$leaf] = true;
        }

        return new DataRunPlan(
            $byKind,
            $lineFilters,
            $lookupDemand,
            $lookupRules,
            $typedRules,
            $untypedRules,
            $genericBlocks,
            $verbatimLeaves,
            $typedBlockParents,
        );
    }

    /**
     * @phpstan-param array<string, list<Rule>> $byKind
     *
     * @phpstan-return array{TypedRules, UntypedRules}
     */
    private static function typedPlan(array $byKind): array
    {
        $typedRules = ['inline' => [], 'block' => []];
        $untypedRules = ['inline' => [], 'block' => []];
        foreach (['inline', 'block'] as $kind) {
            foreach ($byKind[$kind] as $rule) {
                if ($rule['types'] === null) {
                    $untypedRules[$kind][] = $rule;

                    continue;
                }
                foreach ($rule['types'] as $type) {
                    if (is_string($type)) {
                        $typedRules[$kind][$type][] = $rule;
                    }
                }
            }
        }

        return [$typedRules, $untypedRules];
    }

    /**
     * @phpstan-return array{array<string, true>, array<string, array<string, true>|null>, GenericBlocks}
     *
     * @param list<Rule> $rules
     */
    private static function blockPlan(array $rules): array
    {
        $typedBlocks = [];
        $typedBlockParents = [];
        $genericBlocks = [];
        foreach ($rules as $rule) {
            if ($rule['types'] !== null) {
                $typedBlockParents[$rule['id']] = self::requiredValues($rule['when'], 'parent.type');
                foreach ($rule['types'] as $type) {
                    if (is_string($type)) {
                        $typedBlocks[$type] = true;
                    }
                }

                continue;
            }
            $genericBlocks[] = [
                'id' => $rule['id'],
                'parents' => self::requiredValues($rule['when'], 'parent.type'),
                'itemOwners' => self::requiredValues($rule['when'], 'item_owner.type'),
            ];
        }

        return [$typedBlocks, $typedBlockParents, $genericBlocks];
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function requiredTexts(mixed $when): array
    {
        if (!is_array($when)) {
            return [];
        }
        $terms = is_array($when['all'] ?? null) ? $when['all'] : [$when];
        $out = [];
        foreach ($terms as $term) {
            if (!is_array($term)) {
                continue;
            }
            if (is_array($term['all'] ?? null)) {
                array_push($out, ...self::requiredTexts($term));
            }
            array_push($out, ...self::requiredTextTerms($term));
        }

        return $out;
    }

    /**
     * @phpstan-param array<mixed> $term
     *
     * @phpstan-return list<array{string, string, string}>
     */
    private static function requiredTextTerms(array $term): array
    {
        $out = [];
        foreach (['eq', 'starts', 'contains'] as $operator) {
            $args = $term[$operator] ?? null;
            if (!is_array($args)) {
                continue;
            }
            $field = is_array($args[0] ?? null) ? ($args[0]['f'] ?? null) : null;
            $literal = $args[1] ?? null;
            if (in_array($field, ['body', 'text'], true) && is_string($literal) && $literal !== '') {
                $out[] = [$field, $operator, $literal];
            }
        }

        return $out;
    }
}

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
 * @phpstan-type LookupDemand list<array{string, list<mixed>|null, array<string, true>, array<string, true>}>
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
    /**
     * @var array<string, mixed>|null
     */
    private static ?array $data = null;

    /**
     * @var array<string, true>|null
     */
    private static ?array $ids = null;

    /**
     * @var list<Rule>|null
     */
    private static ?array $rulesCache = null;

    /**
     * @var list<Rule>|null The rules over attribute records (C2-W-148).
     */
    private static ?array $attributeRulesCache = null;

    /**
     * @var array{node: array<string, true>, item: array<string, true>}|null
     */
    private static ?array $nodeFields = null;

    /**
     * @var array<string, array{node: array<string, true>, item: array<string, true>}>
     */
    private static array $nodeFieldsByType = [];

    /**
     * @var array<string, list<array{0: bool, 1: list<string>}>> `nodeData` plans: whether a path is the children, and its parts.
     */
    private static array $nodePlans = [];

    /**
     * @var array<string, list<list<string>>> The parts of each item path, by node type.
     */
    private static array $itemPlans = [];

    private static ?string $nodeTypesKey = null;

    /**
     * @var array<string, true>
     */
    private static array $nodeTypes = [];

    public static function enabled(): bool
    {
        return (self::data()['rules'] ?? []) !== [];
    }

    /**
     * @return array<string, true>
     */
    public static function ids(): array
    {
        if (self::$ids === null) {
            self::$ids = [];
            foreach ([...self::rules(), ...self::attributeRules()] as $rule) {
                self::$ids[$rule['id']] = true;
            }
        }

        return self::$ids;
    }

    /**
     * The ids of the data rules over line records.
     *
     * @return array<string, true>
     */
    public static function lineIds(): array
    {
        $ids = [];
        foreach (self::rules() as $rule) {
            if ($rule['over'] === 'line') {
                $ids[$rule['id']] = true;
            }
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    public static function data(): array
    {
        if (self::$data === null) {
            $file = dirname(__DIR__, 2) . '/spec/data/lint-model.json';
            $decoded = is_file($file) ? json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
            $data = [];
            foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
                if (is_string($key)) {
                    $data[$key] = $value;
                }
            }
            self::$data = $data;
        }

        return self::$data;
    }

    /**
     * @return list<Rule>
     */
    public static function rules(): array
    {
        if (self::$rulesCache !== null) {
            return self::$rulesCache;
        }
        $rules = [];
        foreach (self::rawRules() as $rule) {
            if (
                is_array($rule) && is_string($rule['id'] ?? null)
                && in_array($rule['over'] ?? null, ['line', 'block', 'inline'], true)
            ) {
                $rule['verbatim'] = is_array($rule['verbatim'] ?? null) ? $rule['verbatim'] : [];
                $rule['types'] = is_array($rule['types'] ?? null) ? $rule['types'] : null;
                $rule['when'] = $rule['when'] ?? null;
                $over = (string)$rule['over'];
                $rule['pre'] = self::prefilter($rule['when'], $over);
                $rule['early'] = self::earlyTerms($rule['when'], $over);
                $rule['key'] = $over . ' ' . $rule['id'];
                if ($rule['id'] === 'list-marker-below-content-column') {
                    $rule['let'] = self::portOpenListLet($rule['let'] ?? null);
                    $rule['report'] = self::portOpenListReport($rule['report'] ?? null);
                }
                $rules[] = $rule;
            }
        }

        return self::$rulesCache = $rules;
    }

    /**
     * @return list<Rule>
     */
    public static function attributeRules(): array
    {
        if (self::$attributeRulesCache !== null) {
            return self::$attributeRulesCache;
        }
        $rules = [];
        foreach (self::rawRules() as $rule) {
            if (is_array($rule) && is_string($rule['id'] ?? null) && ($rule['over'] ?? null) === 'attribute') {
                $rule['verbatim'] = [];
                $rule['types'] = is_array($rule['types'] ?? null) ? $rule['types'] : null;
                $rule['when'] = $rule['when'] ?? null;
                $rule['pre'] = [];
                $rule['early'] = [];
                $rule['key'] = 'attribute ' . $rule['id'];
                $rules[] = $rule;
            }
        }

        return self::$attributeRulesCache = $rules;
    }

    /**
     * @return array<mixed>
     */
    private static function rawRules(): array
    {
        $raw = self::data()['rules'] ?? [];

        return is_array($raw) ? $raw : [];
    }

    /**
     * C2-B-055 in the merged 0.2 rule: an intervening paragraph leaves the deeper list open.
     * Keep the port idempotent so a later spec pin can contain the same rule directly.
     *
     * @param mixed $let
     *
     * @return mixed
     */
    private static function portOpenListLet(mixed $let): mixed
    {
        if (is_array($let) && is_array($let['previous'] ?? null)) {
            $previous = $let['previous'];
            if (is_array($previous['lookup'] ?? null)) {
                $lookup = $previous['lookup'];
                unset($lookup['before']);
                $previous['lookup'] = $lookup;
                $let['previous'] = $previous;
            }
        }

        return $let;
    }

    /**
     * @param mixed $reports
     *
     * @return mixed
     */
    private static function portOpenListReport(mixed $reports): mixed
    {
        if (!is_array($reports) || !is_array($reports[1] ?? null)) {
            return $reports;
        }
        $second = $reports[1];
        $when = $second['when'] ?? null;
        if (!is_array($when) || !is_array($when['all'] ?? null)) {
            return $reports;
        }
        $terms = $when['all'];
        foreach ($terms as $index => $term) {
            if (!is_array($term) || !is_array($term['eq'] ?? null)) {
                continue;
            }
            $equals = $term['eq'];
            if (is_array($equals[0] ?? null) && ($equals[0]['v'] ?? null) === 'list_prev' && ($equals[1] ?? null) === 'list') {
                $terms[$index] = ['in' => [['v' => 'list_prev'], ['list', 'paragraph']]];
            }
        }
        $when['all'] = $terms;
        $second['when'] = $when;
        $reports[1] = $second;

        return $reports;
    }

    /**
     * The terms of a `when` that compare a plain record field with a literal: they read nothing lazily and set no match
     * groups, so a record that fails one fails the rule.
     *
     * @param mixed $when
     * @param string $over
     *
     * @return list<array{0: string, 1: string, 2: mixed}> Operator, field, literal.
     */
    private static function prefilter(mixed $when, string $over): array
    {
        if (!is_array($when) || array_is_list($when)) {
            return [];
        }
        $op = array_key_first($when);
        if ($op === 'all' && is_array($when['all'])) {
            $out = [];
            foreach ($when['all'] as $term) {
                array_push($out, ...self::prefilter($term, $over));
            }

            return $out;
        }
        $args = $when[$op];
        if (!in_array($op, ['eq', 'in', 'starts', 'contains'], true) || !is_array($args) || !array_key_exists(1, $args)) {
            return [];
        }
        $left = $args[0];
        $field = is_array($left) && !array_is_list($left) && array_key_first($left) === 'f' ? $left['f'] : null;
        $literal = $args[1];
        if (
            !is_string($field) || str_contains($field, '.')
            || in_array($field, ['ancestors', 'ancestor_ids', 'node', 'layout', 'raw_ref', 'key_text'], true)
            || ($field === 'text' && $over === 'block')
            || (is_array($literal) && !array_is_list($literal))
        ) {
            return [];
        }
        if ($op === 'in') {
            return is_array($literal) || is_string($literal) ? [['in', $field, DataRules::set($literal)]] : [];
        }
        if ($op !== 'eq' && !is_string($literal)) {
            return [];
        }

        return is_array($literal) ? [] : [[$op, $field, $literal]];
    }

    /**
     * Unconditional terms that can reject a block before its full data record is built.
     * Terms under `any` and `not` cannot reject it on their own.
     *
     * @return list<array{0: string, 1: string, 2: mixed}>
     */
    private static function earlyTerms(mixed $when, string $over): array
    {
        if (!is_array($when) || array_is_list($when)) {
            return [];
        }
        if (is_array($when['all'] ?? null)) {
            $terms = [];
            foreach ($when['all'] as $part) {
                array_push($terms, ...self::earlyTerms($part, $over));
            }

            return $terms;
        }
        if (is_string($when['has'] ?? null) && str_starts_with($when['has'], 'node.')) {
            return [['has', substr($when['has'], 5), null]];
        }
        foreach (['eq', 'in', 'starts', 'contains', 'matches'] as $op) {
            $terms = self::earlyOperatorTerm($when, $over, $op);
            if ($terms !== []) {
                return $terms;
            }
        }

        return [];
    }

    /**
     * @phpstan-param array<mixed> $when
     *
     * @phpstan-return EarlyTerms
     */
    private static function earlyOperatorTerm(array $when, string $over, string $op): array
    {
        $args = $when[$op] ?? null;
        if (!is_array($args) || !is_array($args[0] ?? null) || !is_string($args[0]['f'] ?? null)) {
            return [];
        }
        $field = $args[0]['f'];
        $literal = $args[1] ?? null;
        if (
            ($field === 'text' || ($over === 'line' && $field === 'body'))
            && is_string($literal) && in_array($op, ['eq', 'starts', 'contains', 'matches'], true)
        ) {
            $flags = is_string($args[2] ?? null) ? $args[2] : '';

            return [[$op, $field, $op === 'matches' ? DataRules::pattern($literal, $flags) : $literal]];
        }
        if (
            str_starts_with($field, 'node.') && in_array($op, ['eq', 'in'], true)
            && ($op === 'in' ? (is_string($literal) || (is_array($literal) && array_is_list($literal))) : !is_array($literal))
        ) {
            return [[$op, substr($field, 5), $op === 'in' ? DataRules::set($literal) : $literal]];
        }

        return [];
    }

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
     * @return array<string, array{node: array<string, true>, item: array<string, true>}>
     */
    private static function fieldsByNodeType(Context $context): array
    {
        $byType = [];
        foreach (self::rules() as $rule) {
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
     * @return array<string, true>
     */
    public static function nodeTypes(Context $context): array
    {
        $key = self::activeKey($context);
        if ($key !== self::$nodeTypesKey) {
            self::$nodeTypesKey = $key;
            self::$nodeTypes = self::collectNodeTypes($context);
        }

        return self::$nodeTypes;
    }

    /**
     * The ids of the active data rules, which decide every plan derived from the rule data.
     */
    public static function activeKey(Context $context): string
    {
        $key = '';
        foreach (self::rules() as $rule) {
            $key .= $context->activeRule($rule['id']) ? '1' : '0';
        }

        return $key;
    }

    /**
     * @return array<string, true>
     */
    private static function collectNodeTypes(Context $context): array
    {
        $types = [];
        $fields = ['node' => [], 'item' => []];
        $byType = self::fieldsByNodeType($context);
        foreach (self::rules() as $rule) {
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

        $lookupTypes = [];
        foreach (self::rules() as $rule) {
            if (!$context->activeRule($rule['id'])) {
                continue;
            }
            $blocks = [];
            $inline = [];
            self::lookupTypes($rule, $blocks, $inline);
            foreach (array_keys($blocks + $inline) as $type) {
                $types[$type] = true;
                $lookupTypes[$type] = true;
            }
        }
        self::$nodeFields = $fields;
        self::$nodeFieldsByType = $byType;
        self::$nodePlans = [];
        self::$itemPlans = [];
        foreach ($lookupTypes as $type => $_) {
            self::$nodeFieldsByType[$type] = $fields;
        }

        return $types;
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
     * The node and item paths of a node type, split into their parts.
     *
     * @param string $type
     *
     * @return array{0: list<array{0: bool, 1: list<string>}>, 1: list<list<string>>} The node paths, then the item paths.
     */
    public static function nodePlan(string $type): array
    {
        if (isset(self::$nodePlans[$type], self::$itemPlans[$type])) {
            return [self::$nodePlans[$type], self::$itemPlans[$type]];
        }
        $fields = self::$nodeFieldsByType[$type] ?? self::$nodeFields;
        if ($fields === null) {
            $fields = ['node' => [], 'item' => []];
            foreach (self::rules() as $rule) {
                self::gatherFields($rule, $fields);
            }
            self::$nodeFields = $fields;
        }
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
        self::$nodePlans[$type] = $plan;
        $items = [];
        foreach ($fields['item'] as $itemPath => $_) {
            $items[] = explode('.', (string)$itemPath);
        }
        self::$itemPlans[$type] = $items;

        return [$plan, $items];
    }

    // Read only unconditional literal predicates for safe prefiltering.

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
     *
     * @return array<int, mixed>
     */
    public static function plan(Context $context): array
    {
        $data = self::data();
        /** @var ByKind $byKind */
        $byKind = ['line' => [], 'block' => [], 'inline' => []];
        $lineFilters = [];
        foreach (self::rules() as $rule) {
            if ($context->activeRule($rule['id'])) {
                $byKind[$rule['over']][] = $rule;
                if ($rule['over'] === 'line') {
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
        [$typedBlocks, $typedBlockParents, $genericBlocks] = self::blockPlan($byKind['block']);
        $verbatimLeaves = [];
        foreach (is_array($data['verbatim_leaves'] ?? null) ? $data['verbatim_leaves'] : [] as $leaf) {
            if (is_string($leaf) || is_int($leaf)) {
                $verbatimLeaves[$leaf] = true;
            }
        }

        return [
            $byKind, $lineFilters, $lookupDemand, $lookupRules,
            $typedRules, $untypedRules, $typedBlocks, $genericBlocks, $verbatimLeaves, $typedBlockParents,
        ];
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
     * @phpstan-param list<Rule> $rules
     *
     * @phpstan-return array{array<string, true>, array<string, array<string, true>|null>, GenericBlocks}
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

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * Compiles the rules of the lint model (C2-W-103) for the interpreter: their prefilters and early terms, with each
 * named set of the model resolved to its members.
 *
 * @phpstan-import-type Rule from \MarkupCarve\Carve\Lint\DataRulePlan
 * @phpstan-import-type EarlyTerms from \MarkupCarve\Carve\Lint\DataRulePlan
 *
 * @internal
 */
final readonly class DataRuleCompiler
{
    /**
     * @param array<string, array<string>> $sets The named sets of the model, as `DataRules::set` reads them.
     */
    public function __construct(private array $sets)
    {
    }

    /**
     * The rules over line, block and inline records.
     *
     * @param array<mixed> $raw The `rules` of the model.
     *
     * @return list<Rule>
     */
    public function rules(array $raw): array
    {
        $rules = [];
        foreach ($raw as $rule) {
            if (
                is_array($rule) && is_string($rule['id'] ?? null)
                && in_array($rule['over'] ?? null, ['line', 'block', 'inline'], true)
            ) {
                $rule['verbatim'] = is_array($rule['verbatim'] ?? null) ? $rule['verbatim'] : [];
                $rule['types'] = is_array($rule['types'] ?? null) ? $rule['types'] : null;
                $rule['when'] = $rule['when'] ?? null;
                $over = (string)$rule['over'];
                $rule['pre'] = $this->prefilter($rule['when'], $over);
                // The tag scanner handles the full line once. Its only necessary early test is a literal opener.
                $rule['early'] = $rule['id'] === 'bare-html-tag'
                    ? [['contains', 'text', '<']] : $this->earlyTerms($rule['when'], $over);
                $rule['key'] = $over . ' ' . $rule['id'];
                if ($rule['id'] === 'list-marker-below-content-column') {
                    $rule['let'] = $this->portOpenListLet($rule['let'] ?? null);
                    $rule['report'] = $this->portOpenListReport($rule['report'] ?? null);
                }
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /**
     * The rules over attribute records (C2-W-148).
     *
     * @param array<mixed> $raw The `rules` of the model.
     *
     * @return list<Rule>
     */
    public function attributeRules(array $raw): array
    {
        $rules = [];
        foreach ($raw as $rule) {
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

        return $rules;
    }

    /**
     * C2-B-055 in the merged 0.2 rule: an intervening paragraph leaves the deeper list open.
     * Keep the port idempotent so a later spec pin can contain the same rule directly.
     *
     * @param mixed $let
     *
     * @return mixed
     */
    private function portOpenListLet(mixed $let): mixed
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
    private function portOpenListReport(mixed $reports): mixed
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
    private function prefilter(mixed $when, string $over): array
    {
        if (!is_array($when) || array_is_list($when)) {
            return [];
        }
        $op = array_key_first($when);
        if ($op === 'all' && is_array($when['all'])) {
            $out = [];
            foreach ($when['all'] as $term) {
                array_push($out, ...$this->prefilter($term, $over));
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
            if (is_string($literal)) {
                return [['in', $field, $this->sets[$literal] ?? []]];
            }

            return is_array($literal) ? [['in', $field, $literal]] : [];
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
    private function earlyTerms(mixed $when, string $over): array
    {
        if (!is_array($when) || array_is_list($when)) {
            return [];
        }
        if (is_array($when['all'] ?? null)) {
            $terms = [];
            foreach ($when['all'] as $part) {
                array_push($terms, ...$this->earlyTerms($part, $over));
            }

            return $terms;
        }
        if (is_string($when['has'] ?? null) && str_starts_with($when['has'], 'node.')) {
            return [['has', substr($when['has'], 5), null]];
        }
        foreach (['eq', 'in', 'starts', 'contains', 'matches'] as $op) {
            $terms = $this->earlyOperatorTerm($when, $over, $op);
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
    private function earlyOperatorTerm(array $when, string $over, string $op): array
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
        if (!str_starts_with($field, 'node.')) {
            return [];
        }
        if ($op === 'in' && (is_string($literal) || (is_array($literal) && array_is_list($literal)))) {
            return [[$op, substr($field, 5), is_string($literal) ? $this->sets[$literal] ?? [] : $literal]];
        }
        if ($op === 'eq' && !is_array($literal)) {
            return [[$op, substr($field, 5), $literal]];
        }

        return [];
    }
}

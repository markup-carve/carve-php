<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use Closure;
use LogicException;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Generated\Tables;

/**
 * The data rules of the lint model (C2-W-103), compiled once per process, and the plan of each set of active rules.
 *
 * @phpstan-import-type Rule from \MarkupCarve\Carve\Lint\DataRulePlan
 *
 * @internal
 */
final class DataRuleSet
{
    /**
     * D1: a memo of input-independent compiled data, on the lint static allowlist.
     */
    private static ?self $shared = null;

    /**
     * @var array<string, array<string>> The named sets of the model (`text_leaves`, `verbatim_leaves`, ...).
     */
    public readonly array $sets;

    /**
     * @var list<Rule>
     */
    public readonly array $rules;

    /**
     * @var list<Rule> The rules over attribute records (C2-W-148).
     */
    public readonly array $attributeRules;

    /**
     * @var array<string, true>
     */
    public readonly array $ids;

    /**
     * @var array<string, true> The ids of the data rules over line records.
     */
    public readonly array $lineIds;

    private readonly bool $enabled;

    /**
     * @var array<string, true>|null
     */
    private ?array $wildcardInlineLookups = null;

    /**
     * @var array<string, bool>|null
     */
    private ?array $catalogNames = null;

    /**
     * @var array<string, \MarkupCarve\Carve\Lint\ActiveRulePlan> The plan of each set of active rules, by `activeKey`.
     */
    private array $plans = [];

    /**
     * @var array<string, \Closure> The factory of each generated rule file, by file name.
     */
    private array $ruleFactories = [];

    private function __construct()
    {
        $file = dirname(__DIR__, 2) . '/spec/data/lint-model.json';
        $model = is_file($file) ? json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
        $model = is_array($model) ? $model : [];
        $sets = [];
        foreach ($model as $name => $value) {
            if (is_string($name) && is_array($value) && $value !== [] && array_filter($value, is_string(...)) === $value) {
                $sets[$name] = $value;
            }
        }
        $this->sets = $sets;
        $raw = is_array($model['rules'] ?? null) ? $model['rules'] : [];
        $this->enabled = $raw !== [];
        $compiler = new DataRuleCompiler($sets);
        $this->rules = $compiler->rules($raw);
        $this->attributeRules = $compiler->attributeRules($raw);
        $ids = [];
        $lineIds = [];
        foreach ([...$this->rules, ...$this->attributeRules] as $rule) {
            $ids[$rule['id']] = true;
            if ($rule['over'] === 'line') {
                $lineIds[$rule['id']] = true;
            }
        }
        $this->ids = $ids;
        $this->lineIds = $lineIds;
    }

    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function planFor(Context $context): ActiveRulePlan
    {
        return $this->plans[DataRulePlan::activeKey($this->rules, $context)] ??= new ActiveRulePlan($this, $context);
    }

    /**
     * The unbound factory of a generated rule file; each interpreter binds it to itself. A file is loaded once, so
     * a run without opcache does not compile it again.
     *
     * @throws \LogicException
     */
    public function ruleFactory(string $file): Closure
    {
        if (!isset($this->ruleFactories[$file])) {
            $factory = require dirname(__DIR__, 2) . '/resources/generated/lint-rules/' . $file;
            if (!$factory instanceof Closure) {
                throw new LogicException('Generated lint rule file without a factory: ' . $file);
            }
            $this->ruleFactories[$file] = $factory;
        }

        return $this->ruleFactories[$file];
    }

    /**
     * Whether `block-marker-as-text` is the only rule that looks up every inline node.
     */
    public function markerOnlyWildcardInlineLookup(): bool
    {
        return array_diff_key($this->wildcardInlineLookups(), ['block-marker-as-text' => true]) === [];
    }

    /**
     * The ids of the rules that look up every inline node.
     *
     * @return array<string, true>
     */
    public function wildcardInlineLookups(): array
    {
        if ($this->wildcardInlineLookups !== null) {
            return $this->wildcardInlineLookups;
        }
        $ids = [];
        foreach ($this->rules as $rule) {
            $blocks = [];
            $inline = [];
            DataRulePlan::lookupTypes($rule, $blocks, $inline);
            if (isset($inline['*'])) {
                $ids[$rule['id']] = true;
            }
        }

        return $this->wildcardInlineLookups = $ids;
    }

    /**
     * Each name a catalog row registers, its own or that of a node it brings, with whether it counts as marked `ids`.
     *
     * @return array<string, bool>
     */
    public function catalogNames(): array
    {
        if ($this->catalogNames === null) {
            // A row's own mark wins over that of a row that also registers it (`carve.term` beside `carve.glossary`).
            $names = Tables::EXTENSION_ROWS;
            foreach (Tables::EXTENSION_ROWS as $row => $ids) {
                foreach (Standard::definitions($row) ?? [] as $definition) {
                    if (!isset(Tables::EXTENSION_ROWS[$definition->name])) {
                        $names[$definition->name] = ($names[$definition->name] ?? false) || $ids;
                    }
                }
            }
            $this->catalogNames = $names;
        }

        return $this->catalogNames;
    }
}

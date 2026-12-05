<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use Closure;
use stdClass;

/**
 * Generated from spec/data/lint-model.json. Do not edit.
 *
 * @internal
 */
trait LintRules
{
    /** @var array<string, array<string, Closure>> */
    private array $generatedRuleCache = [];

    /** @var array<string, true> */
    private array $generatedReportLoaded = [];

    /** @var array<string, Closure> */
    private array $generatedExprs = [];

    private string $generatedActiveRule = '';

    private function loadGeneratedRule(string $id): void
    {
        if ($this->generatedActiveRule === $id) {
            return;
        }
        if (!isset($this->generatedRuleCache[$id])) {
            $file = dirname(__DIR__, 2) . '/resources/generated/lint-rules/' . rawurlencode($id) . '.php';
            $factory = require $file;
            $this->generatedRuleCache[$id] = $factory->bindTo($this, self::class)();
        }
        $this->generatedExprs = $this->generatedRuleCache[$id];
        $this->generatedActiveRule = $id;
    }

    private function loadGeneratedReport(string $id): void
    {
        if (isset($this->generatedReportLoaded[$id])) {
            return;
        }
        $file = dirname(__DIR__, 2) . '/resources/generated/lint-rules/' . rawurlencode($id) . '.report.php';
        $factory = require $file;
        $report = $factory->bindTo($this, self::class)();
        $this->generatedRuleCache[$id] = array_replace($this->generatedRuleCache[$id], $report);
        $this->generatedExprs = $this->generatedRuleCache[$id];
        $this->generatedReportLoaded[$id] = true;
    }

    private function generatedCall(string $key, stdClass $record): mixed
    {
        $fn = $this->generatedExprs[$key] ?? null;
        if ($fn === null) {
            throw new \LogicException('Unrecognized generated lint expression in ' . $this->generatedActiveRule . ': ' . $key);
        }

        return $fn($record);
    }

    private function value(mixed $expr, stdClass $record): mixed
    {
        if (!is_array($expr) || array_is_list($expr)) {
            return $expr;
        }
        $op = array_key_first($expr);
        if ($op === 'f' && is_string($expr['f'] ?? null)) {
            return $this->field($expr['f'], $record);
        }
        if ($op === 'match' && is_string($expr['match'] ?? null)) {
            return $this->groups[$expr['match']][($expr['at'] ?? null) === 'end' ? 1 : 0] ?? null;
        }
        if ($op === 'v' && is_string($expr['v'] ?? null)) {
            return $this->variable($expr['v'], $record);
        }
        $key = hash('xxh3', json_encode($expr, JSON_THROW_ON_ERROR));

        return $this->generatedCall($key, $record);
    }

    /** @return Closure(stdClass): mixed */
    private function generatedClosure(mixed $expr): Closure
    {
        if (!is_array($expr) || array_is_list($expr)) {
            return static fn (stdClass $record): mixed => $expr;
        }
        $key = hash('xxh3', json_encode($expr, JSON_THROW_ON_ERROR));

        if (!isset($this->generatedExprs[$key])) {
            throw new \LogicException('Unrecognized generated lint value in ' . $this->generatedActiveRule . ': ' . json_encode($expr));
        }

        return $this->generatedExprs[$key];
    }
}
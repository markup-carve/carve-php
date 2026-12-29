<?php

declare(strict_types=1);

use MarkupCarve\Carve\Lint\SpecLintData;

require_once dirname(__DIR__) . '/src/Lint/SpecLintData.php';

/** Generate a PHP method for each distinct expression in the pinned lint model. */
final class LintRuleGenerator
{
    /** @var array<string, string> */
    private array $methods = [];

    /** @var array<string, string> */
    private array $source = [];

    /** @param string $rule The `over id` key the interpreter loads the rule under. */
    private function __construct(private readonly string $rule)
    {
    }

    /** @return array<string, string> Paths relative to the project root and their generated contents. */
    public static function generateFiles(string $dataDirectory): array
    {
        $model = (new SpecLintData(dirname($dataDirectory, 2)))->model();
        $files = ['src/Generated/LintRules.php' => self::runtime()];
        foreach ($model['rules'] as $rule) {
            $id = $rule['id'] ?? null;
            if (!is_string($id) || preg_match('/^[a-z0-9\/-]+$/', $id) !== 1) {
                throw new LogicException('Invalid lint rule id');
            }
            if ($id === 'list-marker-below-content-column') {
                $rule = self::portOpenListRule($rule);
            }
            $when = new self($rule['over'] . ' ' . $id);
            $report = new self($rule['over'] . ' ' . $id);
            foreach (['when', 'let', 'each', 'report', 'range', 'values'] as $part) {
                if (isset($rule[$part])) {
                    $builder = in_array($part, ['when', 'let'], true) ? $when : $report;
                    if ($part === 'let' || $part === 'values') {
                        foreach ($rule[$part] as $entry) {
                            $builder->collect($entry);
                            if ($part === 'let') {
                                $report->collect($entry);
                            }
                        }
                        continue;
                    }
                    if ($part === 'each') {
                        $builder->collect($rule['each']['matches'][0] ?? $rule['each']['pairs'][0] ?? null);
                        continue;
                    }
                    $builder->collect($rule[$part]);
                }
            }
            $name = rawurlencode($rule['over'] . ' ' . $id);
            $files['resources/generated/lint-rules/' . $name . '.php'] = $when->ruleFile();
            $files['resources/generated/lint-rules/' . $name . '.report.php'] = $report->ruleFile();
        }

        $files['src/Option/LintRule.php'] = self::ruleEnum($dataDirectory);

        return $files;
    }

    private static function ruleEnum(string $dataDirectory): string
    {
        $catalog = ['rules' => (new SpecLintData(dirname($dataDirectory, 2)))->catalog()];
        $ids = [];
        foreach ($catalog['rules'] as $entry) {
            if (($entry['channel'] ?? null) === 'lint' && is_string($entry['id'] ?? null)) {
                $ids[] = $entry['id'];
            }
        }
        sort($ids, SORT_STRING);
        $cases = [];
        foreach ($ids as $id) {
            $name = str_replace(' ', '', ucwords(str_replace(['-', '/'], ' ', $id)));
            $cases[] = "    case $name = '$id';";
        }

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace MarkupCarve\\Carve\\Option;\n\n"
            . "/**\n * Generated from spec/data/lint-rules.json. Do not edit.\n */\n"
            . "enum LintRule: string\n{\n" . implode("\n", $cases) . "\n}\n";
    }

    private static function runtime(): string
    {
        return <<<'PHPFILE'
<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use Closure;
use MarkupCarve\Carve\Lint\DataRuleSet;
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
            $factory = DataRuleSet::shared()->ruleFactory(rawurlencode($id) . '.php');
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
        $factory = DataRuleSet::shared()->ruleFactory(rawurlencode($id) . '.report.php');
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
PHPFILE;
    }

    private function ruleFile(): string
    {
        $entries = implode("\n", $this->source);

        return <<<PHPFILE
<?php

declare(strict_types=1);

namespace MarkupCarve\\Carve\\Generated;

use MarkupCarve\\Carve\\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    \$functions = [];
$entries

    return \$functions;
};
PHPFILE;
    }

    /** @param array<string, mixed> $rule @return array<string, mixed> */
    private static function portOpenListRule(array $rule): array
    {
        if (is_array($rule['let']['previous']['lookup'] ?? null)) {
            unset($rule['let']['previous']['lookup']['before']);
        }
        $terms = $rule['report'][1]['when']['all'] ?? null;
        if (is_array($terms)) {
            foreach ($terms as $i => $term) {
                $eq = $term['eq'] ?? null;
                if (is_array($eq) && ($eq[0]['v'] ?? null) === 'list_prev' && ($eq[1] ?? null) === 'list') {
                    $rule['report'][1]['when']['all'][$i] = ['in' => [['v' => 'list_prev'], ['list', 'paragraph']]];
                }
            }
        }

        return $rule;
    }

    private function collect(mixed $value): void
    {
        if (!is_array($value)) {
            return;
        }
        if ($value !== [] && !array_is_list($value) && self::isExpression($value)) {
            $this->method($value);

            return;
        }
        foreach ($value as $part) {
            $this->collect($part);
        }
    }

    /** @param array<mixed> $value */
    private static function isExpression(array $value): bool
    {
        $op = array_key_first($value);

        if (!is_string($op) || !in_array($op, self::OPERATORS, true)) {
            return false;
        }
        if (in_array($op, ['eq', 'ne', 'lt', 'le', 'gt', 'ge', 'add', 'sub', 'in', 'contains', 'starts', 'matches', 'concat', 'slice', 'extend_left', 'skip_right'], true)) {
            return is_array($value[$op]) && array_key_exists(1, $value[$op]);
        }
        if (in_array($op, ['column', 'join', 'nth'], true)) {
            return is_array($value[$op]) && array_is_list($value[$op]) && array_key_exists(1, $value[$op]);
        }

        return true;
    }

    private const OPERATORS = [
        'f', 'v', 'match', 'has', 'all', 'any', 'not', 'if', 'some', 'count', 'lookup', 'index_of',
        'json_escape', 'eq', 'ne', 'lt', 'le', 'gt', 'ge', 'add', 'sub', 'in', 'contains', 'starts',
        'matches', 'concat', 'slice', 'extend_left', 'skip_right', 'len', 'trim_end', 'words',
        'text_from', 'lower', 'nfc', 'fold', 'fold_space', 'plain_list', 'quoted_list',
        'percent_decode', 'join', 'nth', 'column', 'find', 'run', 'attribute_line',
    ];

    /** @param array<mixed> $expr */
    private function method(array $expr): string
    {
        $key = json_encode($expr, JSON_THROW_ON_ERROR);
        if (isset($this->methods[$key])) {
            return $this->methods[$key];
        }
        $id = hash('xxh3', $key);
        if (in_array($id, $this->methods, true)) {
            throw new LogicException('Lint expression hash collision');
        }
        $this->methods[$key] = $id;
        $body = $this->body($expr);
        $returnType = isset($expr['matches']) ? 'bool' : 'mixed';
        $this->source[] = "    \$functions['" . $id . "'] = function (stdClass \$record) : $returnType {\n$body\n    };";

        return $id;
    }

    private function child(mixed $expr, string $record = '$record'): string
    {
        if (is_array($expr) && !array_is_list($expr) && self::isExpression($expr)) {
            $op = array_key_first($expr);
            if ($op === 'f' && is_string($expr['f'])) {
                return $this->fieldCode($expr['f'], $record);
            }
            if ($op === 'has' && is_string($expr['has'])) {
                return '$this->field(' . var_export($expr['has'], true) . ', ' . $record . ') !== null';
            }
            if ($op === 'match' && is_string($expr['match'])) {
                return '$this->groups[' . var_export($expr['match'], true) . ']['
                    . (($expr['at'] ?? null) === 'end' ? '1' : '0') . '] ?? null';
            }
            $inline = $this->inlineChild($op, $expr[$op], $record);
            if ($inline !== null) {
                return $inline;
            }

            // Through the interpreter's own map, so a closure holds no reference cycle the run cannot break.
            return '$this->generatedRuleCache[' . var_export($this->rule, true) . ']['
                . var_export($this->method($expr), true) . '](' . $record . ')';
        }

        return var_export($expr, true);
    }

    private function inlineChild(string $op, mixed $arg, string $record): ?string
    {
        return $this->inlineLogicalChild($op, $arg, $record)
            ?? $this->inlineScalarChild($op, $arg, $record);
    }

    private function inlineLogicalChild(string $op, mixed $arg, string $record): ?string
    {
        if ($op === 'v' && is_string($arg)) {
            return '$this->variable(' . var_export($arg, true) . ', ' . $record . ')';
        }
        if ($op === 'not') {
            return '(!self::truthy(' . $this->child($arg, $record) . '))';
        }
        if ($op === 'eq' || $op === 'ne') {
            return '((' . $this->child($arg[0], $record) . ') ' . ($op === 'eq' ? '===' : '!==')
                . ' (' . $this->child($arg[1], $record) . '))';
        }
        if ($op === 'sub') {
            return '(self::integer(' . $this->child($arg[0], $record) . ') - self::integer('
                . $this->child($arg[1], $record) . '))';
        }
        if ($op === 'all' || $op === 'any') {
            $join = $op === 'all' ? ' && ' : ' || ';
            $parts = array_map(fn (mixed $part): string => 'self::truthy(' . $this->child($part, $record) . ')', $arg);

            return '(' . ($parts === [] ? ($op === 'all' ? 'true' : 'false') : implode($join, $parts)) . ')';
        }
        if ($op === 'if') {
            return '(self::truthy(' . $this->child($arg[0], $record) . ') ? '
                . $this->child($arg[1], $record) . ' : ' . $this->child($arg[2], $record) . ')';
        }
        if ($op === 'in') {
            return 'in_array(' . $this->child($arg[0], $record) . ', self::set('
                . $this->child($arg[1], $record) . '), true)';
        }
        return null;
    }

    private function inlineScalarChild(string $op, mixed $arg, string $record): ?string
    {
        if ($op === 'len') {
            $field = is_array($arg) && array_keys($arg) === ['f'] && is_string($arg['f']) ? $this->fieldCode($arg['f'], $record) : '';

            return str_starts_with($field, '$this->field(')
                ? '$this->fieldLength(' . substr($field, strlen('$this->field('))
                : 'self::lengthValue(' . $this->child($arg, $record) . ')';
        }
        if ($op === 'starts' || $op === 'contains') {
            $method = $op === 'starts' ? 'startsValue' : 'containsValue';

            return 'self::' . $method . '(' . $this->child($arg[0], $record) . ', '
                . $this->child($arg[1], $record) . ')';
        }
        if (in_array($op, ['lt', 'le', 'gt', 'ge'], true)) {
            return 'self::compareValue(' . var_export($op, true) . ', ' . $this->child($arg[0], $record)
                . ', ' . $this->child($arg[1], $record) . ')';
        }
        if ($op === 'slice') {
            return 'self::sliceValue(' . $this->child($arg[0], $record) . ', '
                . $this->child($arg[1], $record) . ', '
                . (array_key_exists(2, $arg) ? $this->child($arg[2], $record) : 'null') . ', '
                . (array_key_exists(2, $arg) ? 'true' : 'false') . ')';
        }

        return null;
    }

    /** @param array<mixed> $expr */
    private function body(array $expr): string
    {
        $op = array_key_first($expr);
        $arg = $expr[$op];

        return $this->atomicBody($op, $arg, $expr)
            ?? $this->compositeBody($op, $arg, $expr)
            ?? $this->stringBody($op, $arg)
            ?? $this->operationBody($op, $arg)
            ?? throw new LogicException('Unsupported lint expression operator ' . (string)$op);
    }

    /** @param array<mixed> $expr */
    private function atomicBody(string $op, mixed $arg, array $expr): ?string
    {
        if (in_array($op, ['f', 'has'], true) && is_string($arg)) {
            $field = $op === 'f' ? $this->fieldCode($arg) : '$this->field(' . var_export($arg, true) . ', $record)';

            return '        return ' . $field . ($op === 'has' ? ' !== null' : '') . ';';
        }
        if ($op === 'v' && is_string($arg)) {
            return '        return $this->variable(' . var_export($arg, true) . ', $record);';
        }
        if ($op === 'match' && is_string($arg)) {
            return '        return $this->groups[' . var_export($arg, true) . '][' . (($expr['at'] ?? null) === 'end' ? '1' : '0') . '] ?? null;';
        }
        if ($op === 'all' || $op === 'any') {
            $want = $op === 'all' ? 'false' : 'true';
            $result = $op === 'all' ? 'true' : 'false';
            $parts = '';
            foreach ($arg as $item) {
                $parts .= '        if (self::truthy(' . $this->child($item) . ') === ' . $want . ") {\n            return $want;\n        }\n";
            }
            return $parts . "        return $result;";
        }
        if ($op === 'not') {
            return '        return !self::truthy(' . $this->child($arg) . ');';
        }
        if ($op === 'if') {
            return '        return self::truthy(' . $this->child($arg[0]) . ') ? ' . $this->child($arg[1]) . ' : ' . $this->child($arg[2]) . ';';
        }
        return null;
    }

    /** @param array<mixed> $expr */
    private function compositeBody(string $op, mixed $arg, array $expr): ?string
    {
        if ($op === 'some' || $op === 'count') {
            return $this->listBody($op, $arg);
        }
        if ($op === 'lookup') {
            $this->collect($arg['key'] ?? null);
            if (is_array($arg['key']['if'] ?? null)) {
                $this->collect($arg['key']['if'][0] ?? null);
                $this->collect($arg['key']['if'][1] ?? null);
            }
            $this->collect($arg['from'] ?? null);
            $literal = var_export($arg, true);
            $value = isset($arg['value']) ? 'fn (stdClass $itemRecord): mixed => ' . $this->child($arg['value'], '$itemRecord') : 'null';
            return "        static \$expr = null;\n        static \$site = null;\n        static \$valueOf = null;\n"
                . "        \$expr ??= $literal;\n        \$site ??= self::lookupSite(\$expr, \$this->vars);\n"
                . "        \$valueOf ??= $value;\n        return \$this->lookup(\$expr, \$record, \$site, \$valueOf);";
        }
        if ($op === 'index_of') {
            $this->collect($arg[0] ?? null);
            $this->collect($arg[1] ?? null);
            return '        return $this->valueIndexOf(' . var_export($expr, true) . ', $record);';
        }
        if ($op === 'json_escape') {
            $inner = $this->child($arg);
            return "        \$encoded = json_encode(Utf8::repair(self::string($inner)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);\n        return substr(\$encoded, 1, -1);";
        }
        return null;
    }

    private function stringBody(string $op, mixed $arg): ?string
    {
        if (in_array($op, ['len', 'trim_end', 'words', 'text_from'], true)) {
            return $this->simpleBody($op, $arg);
        }
        if (in_array($op, ['lower', 'nfc', 'fold', 'fold_space', 'plain_list', 'quoted_list', 'percent_decode', 'join', 'nth', 'column', 'find', 'run', 'attribute_line'], true)) {
            $this->collect($arg);
            $method = match ($op) {
                'lower' => 'moreLower', 'nfc' => 'moreNfc', 'fold' => 'moreFold', 'fold_space' => 'moreFoldSpace',
                'plain_list', 'quoted_list' => 'moreList', 'percent_decode' => 'morePercentDecode',
                'join' => 'moreJoin', 'nth' => 'moreNth', 'column' => 'moreColumn', 'find' => 'moreFind',
                'run' => 'moreRun', 'attribute_line' => 'moreAttributeLine',
            };
            return '        return $this->' . $method . '(' . var_export($arg, true) . ', $record, ' . var_export($op, true) . ');';
        }
        return null;
    }

    private function operationBody(string $op, mixed $arg): ?string
    {
        if (in_array($op, ['eq', 'ne', 'lt', 'le', 'gt', 'ge', 'add', 'sub', 'in', 'contains', 'starts', 'matches', 'concat', 'slice', 'extend_left', 'skip_right'], true)) {
            return $this->binaryBody($op, $arg);
        }
        return null;
    }

    private function listBody(string $op, mixed $arg): string
    {
        $in = is_string($arg['in'] ?? null) ? '$this->field(' . var_export($arg['in'], true) . ', $record)' : $this->child($arg['in'] ?? null);
        $from = is_int($arg['from'] ?? null) ? $arg['from'] : 0;
        $where = $this->child($arg['where'] ?? null, '$copy');
        $result = $op === 'some' ? 'false' : '$found';
        $missing = $op === 'some' ? 'false' : '0';
        $hit = $op === 'some' ? 'return true;' : '$found++;';
        $check = $where === 'true' ? $hit : "if ($where) {\n                $hit\n            }";
        return <<<BODY
        \$list = $in;
        if (!is_array(\$list)) {
            return $missing;
        }
        \$found = 0;
        foreach (array_slice(\$list, $from) as \$item) {
            \$copy = clone \$record;
            \$copy->item = \$item;
            $check
        }

        return $result;
BODY;
    }

    private function simpleBody(string $op, mixed $arg): string
    {
        $value = $this->child($arg);
        return match ($op) {
            'len' => "        \$value = $value;\n        return is_string(\$value) ? strlen(\$value) : (is_array(\$value) ? count(\$value) : 0);",
            'trim_end' => '        return rtrim(self::string(' . $value . '), " \\t");',
            'words' => "        return str_replace('_', ' ', self::string($value));",
            'text_from' => "        \$from = self::integer($value);\n        \$line = \$record->line->text ?? \$record->text ?? '';\n        \$start = \$record->line->start ?? \$record->start ?? 0;\n        return rtrim(substr(\$line, \$from - \$start), \" \\t\");",
        };
    }

    private function fieldCode(string $field, string $record = '$record'): string
    {
        $lazy = [
            'ancestors', 'ancestor_ids', 'text', 'node', 'layout', 'raw_ref', 'key_text',
            'column', 'mark_column', 'opener_column', 'opener_text', 'after_quote_mark', 'prev_type',
            'lazy', 'quote_marks',
        ];
        if (!str_contains($field, '.') && !in_array($field, $lazy, true)) {
            return $record . '->' . $field . ' ?? null';
        }
        $parts = explode('.', $field);
        if (count($parts) === 2 && in_array($parts[0], [
            'parent', 'owner', 'item_owner', 'line', 'last_line', 'prev', 'prev2', 'next', 'next2', 'item',
        ], true) && !in_array($parts[1], $lazy, true)) {
            return '$this->simpleRelatedField(' . $record . ', ' . var_export($parts[0], true) . ', ' . var_export($parts[1], true) . ')';
        }

        return '$this->field(' . var_export($field, true) . ', ' . $record . ')';
    }

    /** @param array<mixed> $arg */
    private function binaryBody(string $op, array $arg): string
    {
        $a = $this->child($arg[0]);
        $b = $this->child($arg[1]);
        $start = "        \$a = $a;\n        \$b = $b;\n";
        $dynamicA = is_array($arg[0]) && !array_is_list($arg[0]);
        $dynamicB = is_array($arg[1]) && !array_is_list($arg[1]);

        return $this->comparisonBody($op, $arg, $start, $dynamicA, $dynamicB)
            ?? $this->stringBinaryBody($op, $arg, $start, $dynamicA, $dynamicB)
            ?? $this->binaryOtherBody($op, $arg, $start);
    }

    /** @param array<mixed> $arg */
    private function comparisonBody(string $op, array $arg, string $start, bool $dynamicA, bool $dynamicB): ?string
    {
        if ($op === 'eq' || $op === 'ne') {
            return $start . '        return $a ' . ($op === 'eq' ? '===' : '!==') . ' $b;';
        }
        if (in_array($op, ['lt', 'le', 'gt', 'ge'], true)) {
            $sign = ['lt' => '<', 'le' => '<=', 'gt' => '>', 'ge' => '>='][$op];

            $checks = ($dynamicA || $arg[0] === null ? '$a !== null && ' : '')
                . ($dynamicB || $arg[1] === null ? '$b !== null && ' : '');

            return $start . '        return ' . $checks . '$a ' . $sign . ' $b;';
        }
        if ($op === 'sub') {
            return $start . '        return self::integer($a) - self::integer($b);';
        }
        if ($op === 'in') {
            return $start . '        return in_array($a, self::set($b), true);';
        }
        return null;
    }

    /** @param array<mixed> $arg */
    private function stringBinaryBody(string $op, array $arg, string $start, bool $dynamicA, bool $dynamicB): ?string
    {
        if ($op === 'starts') {
            $checks = ($dynamicA ? 'is_string($a) && ' : '') . ($dynamicB ? 'is_string($b) && ' : '');

            return $start . '        return ' . $checks . 'str_starts_with($a, $b);';
        }
        if ($op === 'contains') {
            if (!$dynamicA && is_array($arg[0])) {
                return $start . '        return in_array($b, $a, true);';
            }
            if (!$dynamicA && is_string($arg[0])) {
                return $start . '        return ' . ($dynamicB ? 'is_string($b) && ' : '') . 'str_contains($a, $b);';
            }
            $stringB = $dynamicB ? 'is_string($b) && ' : '';

            return $start . '        return is_array($a) ? in_array($b, $a, true) : (is_string($a) && ' . $stringB . 'str_contains($a, $b));';
        }
        if ($op === 'matches') {
            return $this->matchBody($arg, $start);
        }
        if ($op === 'slice') {
            $end = array_key_exists(2, $arg) ? 'self::integer(' . $this->child($arg[2]) . ')' : 'null';

            return $start . '        return ' . ($dynamicA ? 'is_string($a) ? ' : '')
                . 'self::slice($a, self::integer($b), ' . $end . ')' . ($dynamicA ? ' : ""' : '') . ';';
        }
        return null;
    }

    /** @param array<mixed> $arg */
    private function binaryOtherBody(string $op, array $arg, string $start): string
    {
        if ($op === 'add' || $op === 'concat') {
            return $this->multiBody($op, $arg, $start);
        }
        $literal = var_export($arg, true);

        return $start . '        return $this->binaryValue(' . var_export($op, true) . ', $a, $b, ' . $literal . ', $record);';
    }

    /**
     * C2-W-139: use the catalog's separators where the ECMAScript whitespace class also admits U+FEFF.
     */
    private function matchPattern(string $pattern): string
    {
        return match ($this->rule) {
            'line block-marker-as-text' => str_replace('\\S', '[^ \\t]', $pattern),
            // Match the UTF-8 bytes of NBSP even when the rest of the subject is malformed.
            'inline glob-shaped-strong' => str_replace('[,\\s]', '(?:[, \\t\\n]|\\xC2\\xA0)', $pattern),
            // A tag starts at '<'. No backtracking into a run without it can find an earlier tag.
            'line bare-html-tag' => str_replace('^(?:[^<]|', '^(?:[^<]++|', $pattern),
            default => $pattern,
        };
    }

    /** @param array<mixed> $arg */
    private function matchBody(array $arg, string $start): string
    {
        $flags = is_string($arg[2] ?? null) ? $arg[2] : '';
        if (is_string($arg[1])) {
            $pattern = var_export($this->matchPattern($arg[1]), true);
            $flagCode = var_export($flags, true);
            if ($this->rule === 'inline unclosed-inline-emphasis' && str_contains($arg[1], '\\s')) {
                $flagCode .= ', true';
            }
            $text = var_export($arg[0], true);

            $guard = is_array($arg[0]) && !array_is_list($arg[0])
                ? "        if (!is_string(\$a)) {\n            return false;\n        }\n" : '';

            return "        static \$pattern = null;\n        \$a = " . $this->child($arg[0]) . ";\n"
                . $guard
                . "        \$pattern ??= self::pattern($pattern, $flagCode);\n"
                . "        if (self::matchOne(\$pattern, \$a, \$parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {\n            return false;\n        }\n"
                . "        \$this->saveGroups(\$parts, \$this->textBase($text, \$record));\n        return true;";
        }

        return $start . '        return $this->matches($a, $b, ' . var_export($flags, true)
            . ', ' . var_export($arg[0], true) . ', $record);';
    }

    /** @param array<mixed> $arg */
    private function multiBody(string $op, array $arg, string $start): string
    {
        if ($op === 'concat') {
            $parts = array_map(fn (mixed $part): string => 'self::string(' . $this->child($part) . ')', $arg);

            return '        return ' . implode(' . ', $parts) . ';';
        }
        $nan = [];
        foreach ([0 => '$a', 1 => '$b'] as $index => $name) {
            if (is_array($arg[$index]) && !array_is_list($arg[$index])) {
                $nan[] = "(is_float($name) && is_nan($name))";
            }
        }
        $body = $start;
        if ($nan !== []) {
            $body .= '        if (' . implode(' || ', $nan) . ") {\n            return NAN;\n        }\n";
        }
        $body .= "        \$sum = 0;\n";
        foreach ($arg as $part) {
            $body .= '        $sum += self::integer(' . $this->child($part) . ");\n";
        }

        return $body . '        return $sum;';
    }

}

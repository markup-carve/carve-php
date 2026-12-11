<?php

declare(strict_types=1);

/** Validation expression generation for schema fields. */
trait ApiValidationChecks
{
    /** @param array<string, scalar|array|null> $schema
     *  @param array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>} $info
     *  @return list<string>
     */
    private function checks(string $name, array $schema, array $info, bool $optional): array
    {
        $var = '$' . $name;
        $prefix = $optional ? "$var !== null && " : '';
        $checks = $this->scalarChecks($name, $schema, $optional);
        if (($schema['type'] ?? null) === 'object' && $info['php'] === '\\MarkupCarve\\Carve\\Ast\\Value\\JsonValue') {
            $method = ($schema['minProperties'] ?? 0) === 1 ? 'isNonEmptyObject' : 'isObject';
            $checks[] = $this->guard($prefix . '!' . $var . '->' . $method . '()', $name);
        }
        if (($schema['not']['type'] ?? null) === 'null') {
            $checks[] = $this->guard($prefix . $var . '->isNull()', $name);
        }
        if (isset($schema['oneOf']) && !isset($schema['oneOf'][0]['properties']['kind']['const'])) {
            $options = array_map(fn (array $option): string => '(' . $this->optionCondition($option, $var) . ')', $schema['oneOf']);
            $checks[] = $this->guard($prefix . "!(\n                " . implode(" ||\n                ",
                $options) . "\n            )", $name);
        }
        foreach ($schema['oneOf'] ?? [] as $option) {
            if (($option['type'] ?? null) !== 'array') {
                continue;
            }
            $element = $this->describe($option['items'], $this->name($name) . 'Item')['php'];
            $arguments = $this->validatorArguments($option, []);
            $checks[] = "if (is_array($var)) {\n            "
                . $this->elementsCall($name, $var, "'$element'", $arguments, 12) . "\n        }";
        }
        if ($info['item'] !== null) {
            $checks[] = $this->guard($prefix . "!array_is_list($var)", $name);
            foreach (['minItems' => '<', 'maxItems' => '>'] as $bound => $operator) {
                if (isset($schema[$bound])) {
                    $checks[] = $this->guard($prefix . "count($var) $operator " . $schema[$bound], $name);
                }
            }
            if (($schema['uniqueItems'] ?? false) === true) {
                $checks[] = $this->guard($prefix . "count(array_unique($var)) !== count($var)", $name);
            }
            $checks = [...$checks, ...$this->listChecks($name, $info, $optional, $schema)];
        }
        return $checks;
    }

    /** @param array<string, scalar|array|null> $schema
     *  @return list<string>
     */
    private function scalarChecks(string $name, array $schema, bool $optional): array
    {
        $var = '$' . $name;
        $prefix = $optional ? "$var !== null && " : '';
        $checks = [];
        if (isset($schema['const'])) {
            $checks[] = $this->guard($prefix . "$var !== " . var_export($schema['const'], true), $name);
        }
        if (isset($schema['not']['const'])) {
            $checks[] = $this->guard($prefix . "$var === " . var_export($schema['not']['const'], true), $name);
        }
        if (isset($schema['enum']) && !is_string($schema['enum'][0])) {
            $checks[] = $this->guard($prefix . '!in_array(' . $var . ', ' . var_export($schema['enum'], true) . ', true)', $name);
        }
        if (($schema['type'] ?? null) === 'number') {
            $checks[] = $this->guard($prefix . "!is_finite($var)", $name);
        }
        foreach (['minimum' => '<', 'maximum' => '>', 'exclusiveMinimum' => '<=', 'exclusiveMaximum' => '>='] as $bound => $operator) {
            if (isset($schema[$bound])) {
                $checks[] = $this->guard($prefix . "$var $operator " . var_export($schema[$bound], true), $name);
            }
        }
        if (isset($schema['minLength']) && $schema['minLength'] === 1) {
            $checks[] = $this->guard($prefix . "$var === ''", $name);
        }
        if (isset($schema['pattern'])) {
            $regex = '~' . str_replace('~', '\\~', $schema['pattern']) . '~uD';
            $checks[] = $this->guard($prefix . "preg_match(\n                " . var_export($regex, true)
                . ",\n                $var,\n            ) !== 1", $name);
        }
        return $checks;
    }

    /** @param array<string, scalar|array|null> $option */
    private function optionCondition(array $option, string $var): string
    {
        if (isset($option['const'])) {
            return "$var === " . var_export($option['const'], true);
        }
        $type = $option['type'] ?? null;
        $predicate = match ($type) {
            'string' => "is_string($var)",
            'integer' => "is_int($var)",
            'boolean' => "is_bool($var)",
            'array' => "is_array($var) && array_is_list($var)",
            default => throw new RuntimeException('Unsupported scalar union option'),
        };
        if (isset($option['pattern'])) {
            $regex = '~' . str_replace('~', '\\~', $option['pattern']) . '~uD';
            $predicate .= ' && preg_match(' . var_export($regex, true) . ", $var) === 1";
        }
        foreach (['minimum' => '>=', 'maximum' => '<=', 'minItems' => '>=', 'maxItems' => '<='] as $bound => $operator) {
            if (isset($option[$bound])) {
                $tested = str_ends_with($bound, 'Items') ? "count($var)" : $var;
                $predicate .= " && $tested $operator " . $option[$bound];
            }
        }
        return $predicate;
    }

    /** @param array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>} $info
     *  @return list<string>
     */
    private function listChecks(string $name, array $info, bool $optional, array $schema): array
    {
        $itemType = $info['item'];
        if ($itemType === null || str_contains($itemType, '|')) {
            return [];
        }
        $arguments = $this->validatorArguments($schema, $info['nodeTypes']);
        $indent = $optional ? 12 : 8;
        $call = $this->elementsCall($name, "\$$name", "$itemType::class", $arguments, $indent);
        if (in_array($itemType, ['string', 'int', 'float', 'bool', 'array'], true)) {
            $call = $this->elementsCall($name, "\$$name", "'$itemType'", $arguments, $indent);
        } elseif ($info['nodeTypes'] !== []) {
            $call = $this->nodeListCheck($name, $itemType, $info['nodeTypes'], $arguments, $schema);
        }
        return [$optional ? "if (\$$name !== null) {\n            $call\n        }" : $call];
    }

    /**
     * Generated node classes of an allowed kind pass on a class lookup; anything else gets the full check, which
     * throws the same error as before.
     *
     * @param list<string> $nodeTypes
     * @param array<string, scalar|array|null> $schema
     */
    private function nodeListCheck(string $name, string $itemType, array $nodeTypes, array $arguments, array $schema): string
    {
        $constant = strtoupper((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $name)) . '_CLASSES';
        $classes = array_map(
            fn (string $kind): string => '\\MarkupCarve\\Carve\\Ast\\Node\\' . $this->nodeName($kind) . '::class => true',
            $nodeTypes,
        );
        $this->classConstants[] = "    /** @var array<class-string, true> */\n    private const $constant = [\n        " . implode(",\n        ", $classes) . ",\n    ];\n\n";
        $condition = "!isset(self::{$constant}[get_debug_type(\$item)])";
        $mode = $schema['items']['not']['properties']['mode']['const'] ?? null;
        if (is_string($mode)) {
            $condition .= "\n                || (\$item instanceof \\MarkupCarve\\Carve\\Ast\\Node\\SnippetUse && \$item->mode === "
                . $this->snippetMode($mode) . ')';
        }
        return "foreach (\$$name as \$item) {\n            if ($condition) {\n                "
            . $this->elementsCall($name, '[$item]', "$itemType::class", $arguments, 16) . "\n            }\n        }";
    }

    /**
     * One `ListValidator::elements()` call, its arguments one per line where a single line would pass 140 columns.
     *
     * @param list<string> $arguments
     */
    private function elementsCall(string $name, string $items, string $type, array $arguments, int $indent): string
    {
        $all = ['self::class', "'$name'", $items, $type, ...$arguments];
        $joined = implode(', ', $all);
        if (str_contains($joined, "\n") || $indent + strlen("ListValidator::elements($joined);") <= 140) {
            return "\\MarkupCarve\\Carve\\Ast\\Value\\ListValidator::elements($joined);";
        }
        $pad = "\n" . str_repeat(' ', $indent + 4);

        return '\\MarkupCarve\\Carve\\Ast\\Value\\ListValidator::elements(' . $pad . implode(',' . $pad, $all) . ",\n"
            . str_repeat(' ', $indent) . ');';
    }

    /** @param array<string, scalar|array|null> $schema
     *  @param list<string> $nodeTypes
     *  @return list<string>
     */
    private function validatorArguments(array $schema, array $nodeTypes): array
    {
        $items = $schema['items'] ?? [];
        $allowed = '[]';
        if ($nodeTypes !== []) {
            $kinds = array_map(fn (string $kind): string => '\\MarkupCarve\\Carve\\Ast\\NodeType::' . $this->nodeName($kind), $nodeTypes);
            $allowed = "[\n                " . implode(",\n                ", $kinds) . ",\n            ]";
        } elseif (isset($items['enum']) && !is_string($items['enum'][0])) {
            $allowed = var_export($items['enum'], true);
        }
        $tuple = $items['prefixItems'] ?? null;
        if ($tuple !== null && (count($tuple) !== 2 || $tuple[0]['type'] !== 'string' || $tuple[1]['type'] !== 'string')) {
            throw new RuntimeException('Unsupported tuple item');
        }
        $regex = static fn (string $pattern): string => var_export('~' . str_replace('~', '\\~', $pattern) . '~uD', true);
        $arguments = [
            $allowed,
            $this->snippetMode($items['not']['properties']['mode']['const'] ?? null),
            $tuple === null ? 'null' : $regex($tuple[0]['pattern']),
            var_export($items['minLength'] ?? null, true),
            isset($items['pattern']) ? $regex($items['pattern']) : 'null',
        ];
        while (count($arguments) > 1 && strtolower((string) end($arguments)) === 'null') {
            array_pop($arguments);
        }
        return count($arguments) === 1 && $allowed === '[]' ? [] : $arguments;
    }

    private function snippetMode(?string $mode): string
    {
        return $mode === null ? 'null' : $this->enums->caseOf('\\' . ApiEnumGenerator::NAMESPACE . '\\SnippetMode', $mode);
    }

    private function guard(string $condition, string $field): string
    {
        return "if ($condition) {\n            throw new \\MarkupCarve\\Carve\\Ast\\CarveNodeError(self::class, '$field', 'Invalid $field');\n        }";
    }
}

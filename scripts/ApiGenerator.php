<?php

declare(strict_types=1);

/** Generates the additive readonly AST surface from the pinned 0.2 schema. */
final class ApiGenerator
{
    use ApiValidationChecks;

    /** @var array<string, array<string, array<string, array-key|bool|float|array|object|null>>> */
    private array $records = [];

    /** @var array<string, string> */
    private array $files = [];

    /** @var array<string, array-key|bool|float|array|object|null> */
    private array $schema;

    /** @var array<string, true> */
    private array $blocks = [];

    /** @var array<string, true> */
    private array $inlines = [];

    private string $hash;

    /** @var array<string, list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}>> */
    private array $classFields = [];

    /** @var array<string, string> Map class to its item class. */
    private array $mapItems = [];

    /** @var list<string> Class constants of the class being emitted. */
    private array $classConstants = [];

    private ApiEnumGenerator $enums;

    public function __construct(private readonly string $root)
    {
        $data = $root . '/spec/data/';
        $names = ['ast-schema.json', 'node-slots.json', 'ast-results.json', 'extensions.json'];
        $bytes = '';
        foreach ($names as $name) {
            $content = file_get_contents($data . $name);
            if ($content === false) {
                throw new RuntimeException("Cannot read pinned schema file $name");
            }
            $bytes .= $name . "\0" . $content . "\0";
        }
        $this->hash = hash('sha256', $bytes);
        $this->enums = new ApiEnumGenerator();
        /** @var array<string, array-key|bool|float|array|object|null> $schema */
        $schema = json_decode((string) file_get_contents($data . $names[0]), true, 512, JSON_THROW_ON_ERROR);
        $this->schema = $schema;
        $this->checkCompanions($data);
        $this->blocks = $this->slotKinds('document');
        $this->inlines = $this->slotKinds('paragraph');
    }

    /** @return array<string, string> */
    public function generate(): array
    {
        $defs = $this->schema['$defs'];
        if (!is_array($defs) || count($defs) !== 76) {
            throw new RuntimeException('Expected 76 pinned node definitions');
        }
        $this->files['src/Ast/NodeType.php'] = $this->emitNodeType($defs);
        $this->files['src/Ast/Node.php'] = $this->emitBase('Node', null);
        $this->files['src/Ast/BlockNode.php'] = $this->emitBase('BlockNode', 'Node');
        $this->files['src/Ast/InlineNode.php'] = $this->emitBase('InlineNode', 'Node');
        $this->files['src/Ast/BlockContent.php'] = $this->emitContent('BlockContent');
        $this->files['src/Ast/InlineContent.php'] = $this->emitContent('InlineContent');
        $this->files['src/Ast/Attributed.php'] = $this->emitAttributed();
        $this->files['src/Ast/Value/JsonValue.php'] = $this->emitJsonValue();
        $this->files['src/Ast/Value/DataValue.php'] = $this->emitDataValue();
        $this->files['src/Ast/Value/NodeSlots.php'] = $this->emitNodeSlots();
        $this->files['src/Ast/Value/ListValidator.php'] = $this->emitListValidator();
        foreach ($this->schema['definitions'] as $name => $definition) {
            if (!is_array($definition)) {
                throw new RuntimeException("Unsupported definition $name");
            }
            $this->describe($definition, $this->name($name));
        }
        foreach ($defs as $name => $definition) {
            if (!is_array($definition)) {
                throw new RuntimeException("Unsupported node $name");
            }
            $class = $this->nodeName($name);
            $base = $this->baseFor($name);
            $this->files["src/Ast/Node/$class.php"] = $this->emitClass(
                $class,
                $definition,
                'MarkupCarve\\Carve\\Ast\\Node',
                $base,
                'return \\MarkupCarve\\Carve\\Ast\\NodeType::' . $class . ';',
                isset($this->blocks[$name], $this->inlines[$name])
                    ? ' implements \\MarkupCarve\\Carve\\Ast\\BlockContent, \\MarkupCarve\\Carve\\Ast\\InlineContent'
                    : '',
            );
        }
        $this->emitValueRecords();
        $this->emitRewriter();
        $this->files += $this->enums->emit($this->header(...));
        ksort($this->files);
        $result = [];
        foreach ($this->files as $path => $code) {
            $result[$this->root . '/' . $path] = $code;
        }
        return $result;
    }

    private function emitValueRecords(): void
    {
        $done = [];
        while (count($done) < count($this->records)) {
            foreach ($this->records as $name => $record) {
                if (isset($done[$name])) {
                    continue;
                }
                $done[$name] = true;
                $base = $record['base'] ?? null;
                $this->files["src/Ast/Value/$name.php"] = $this->emitClass(
                    $name,
                    $record['schema'],
                    'MarkupCarve\\Carve\\Ast\\Value',
                    $base,
                    null,
                );
            }
        }
    }

    private function emitRewriter(): void
    {
        $slots = json_decode((string) file_get_contents($this->root . '/spec/data/node-slots.json'), true, 512, JSON_THROW_ON_ERROR);
        $classes = [];
        foreach (array_keys($slots['nodes']) as $kind) {
            $classes[$kind] = $this->nodeName($kind);
        }
        $generator = new ApiRewriterGenerator(
            $slots['nodes'],
            $slots['recursive']['metadataValue'],
            $classes,
            $this->classFields,
            $this->mapItems,
            $this->header('MarkupCarve\\Carve\\Ast'),
        );
        foreach ($generator->emit() as $path => $code) {
            $this->files[$path] = $code;
        }
    }

    private function checkCompanions(string $data): void
    {
        $names = array_keys($this->schema['$defs']);
        sort($names);
        foreach (['node-slots.json', 'ast-results.json'] as $name) {
            $content = json_decode((string) file_get_contents($data . $name), true, 512, JSON_THROW_ON_ERROR);
            $keys = array_keys($content['nodes']);
            sort($keys);
            if ($keys !== $names) {
                throw new RuntimeException("$name does not match the pinned node kinds");
            }
        }
    }

    /** @return array<string, true> */
    private function slotKinds(string $kind): array
    {
        $items = $this->schema['$defs'][$kind]['properties']['children']['items']['oneOf'];
        $names = [];
        foreach ($items as $item) {
            $names[basename($item['$ref'])] = true;
        }
        return $names;
    }

    private function baseFor(string $kind): string
    {
        if (isset($this->blocks[$kind]) && !isset($this->inlines[$kind])) {
            return '\\MarkupCarve\\Carve\\Ast\\BlockNode';
        }
        if (isset($this->inlines[$kind]) && !isset($this->blocks[$kind])) {
            return '\\MarkupCarve\\Carve\\Ast\\InlineNode';
        }
        return '\\MarkupCarve\\Carve\\Ast\\Node';
    }

    private function nodeName(string $kind): string
    {
        $name = $this->name($kind);
        return in_array($name, ['List', 'Include'], true) ? $name . 'Node' : $name;
    }

    private function name(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $value)));
    }

    private function header(string $namespace): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
            . "// Generated by scripts/generate-api.php from pinned spec data.\n"
            . "// Schema SHA-256: {$this->hash}\n\n";
    }

    private function pendingSurfaceDoc(): string
    {
        return "/**\n * Readonly AST type generated from the pinned 0.2 schema.\n */\n";
    }

    /** @param array<string, array<string, scalar|array|null>> $defs */
    private function emitNodeType(array $defs): string
    {
        $code = $this->header('MarkupCarve\\Carve\\Ast') . $this->pendingSurfaceDoc() . "enum NodeType: string\n{\n";
        foreach ($defs as $name => $definition) {
            $code .= '    case ' . $this->nodeName($name) . ' = ' . var_export($name, true) . ";\n";
        }
        foreach (['BLOCK' => [$this->blocks, 'a document'], 'INLINE' => [$this->inlines, 'a paragraph']] as $constant => [$kinds, $host]) {
            $cases = array_map(fn (string $kind): string => '        self::' . $this->nodeName($kind) . ",\n", array_keys($kinds));
            $code .= "\n    /**\n     * The node types $host holds as children.\n     *\n     * @var list<self>\n     */\n"
                . "    public const $constant = [\n" . implode('', $cases) . "    ];\n";
        }
        return $code . "}\n";
    }

    private function emitBase(string $name, ?string $parent): string
    {
        $extends = $parent === null ? '' : " extends $parent";
        $implements = in_array($name, ['BlockNode', 'InlineNode'], true) ? ' implements ' . str_replace('Node', 'Content', $name) : '';
        // The base declares and sets `id` for every node, so code that holds any node reads it.
        $method = $parent === null
            ? "\n    /**\n     * The host node id (C2-A-224), or null.\n     */\n    public ?string \$id;\n\n"
                . "    protected function __construct(?string \$id)\n    {\n        \$this->id = \$id;\n    }\n\n"
                . "    abstract public function type(): NodeType;\n"
            : '';
        return $this->header('MarkupCarve\\Carve\\Ast') . $this->pendingSurfaceDoc()
            . "abstract readonly class $name$extends$implements\n{" . $method . "}\n";
    }

    private function emitAttributed(): string
    {
        return $this->header('MarkupCarve\\Carve\\Ast') . "use MarkupCarve\\Carve\\Ast\\Value\\Attributes;\n"
            . "use MarkupCarve\\Carve\\Ast\\Value\\NodeData;\n\n"
            . "/**\n * A node kind with authored attributes and namespaced data.\n */\n"
            . "interface Attributed\n{\n    public function attributes(): ?Attributes;\n\n"
            . "    public function nodeData(): ?NodeData;\n\n"
            . "    /**\n     * @return static\n     */\n    public function withAttrs(?Attributes \$attrs): self;\n\n"
            . "    /**\n     * @return static\n     */\n    public function withData(?NodeData \$data): self;\n}\n";
    }

    private function emitContent(string $name): string
    {
        return $this->header('MarkupCarve\\Carve\\Ast') . $this->pendingSurfaceDoc()
            . "interface $name\n{\n    public function type(): NodeType;\n}\n";
    }

    private function emitJsonValue(): string
    {
        return $this->header('MarkupCarve\\Carve\\Ast\\Value') . $this->pendingSurfaceDoc() . <<<'PHP'
final readonly class JsonValue implements DataValue
{
    public function __construct(public string $json)
    {
        json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    public function isObject(): bool
    {
        return json_decode($this->json, false, 512, JSON_THROW_ON_ERROR) instanceof \stdClass;
    }

    public function isNull(): bool
    {
        return json_decode($this->json, false, 512, JSON_THROW_ON_ERROR) === null;
    }

    public function isNonEmptyObject(): bool
    {
        $decoded = json_decode($this->json, false, 512, JSON_THROW_ON_ERROR);
        return $decoded instanceof \stdClass && get_object_vars($decoded) !== [];
    }

    public function isEmptyObject(): bool
    {
        $decoded = json_decode($this->json, false, 512, JSON_THROW_ON_ERROR);
        return $decoded instanceof \stdClass && get_object_vars($decoded) === [];
    }
}
PHP
            . "\n";
    }

    private function emitDataValue(): string
    {
        return $this->header('MarkupCarve\\Carve\\Ast\\Value') . $this->pendingSurfaceDoc()
            . "interface DataValue\n{\n}\n";
    }

    private function emitNodeSlots(): string
    {
        return $this->header('MarkupCarve\\Carve\\Ast\\Value') . $this->pendingSurfaceDoc() . str_replace(
            ['@@BLOCK_TYPES@@', '@@INLINE_TYPES@@', '@@TAB_BODY_TYPES@@', '@@TAB_TITLE_TYPES@@'],
            [
                $this->slotTypeList('block_extension'),
                $this->slotTypeList('inline_extension'),
                $this->tabSlotTypeList('body'),
                $this->tabSlotTypeList('title'),
            ],
            $this->readTemplate('node-slots.php.tpl'),
        );
    }

    private function slotTypeList(string $kind): string
    {
        $items = $this->schema['$defs'][$kind]['properties']['slots']['additionalProperties']['items'];
        $refs = $items['anyOf'] ?? $items['oneOf'];
        return implode(",\n                ", array_map(
            fn (array $ref): string => '\\MarkupCarve\\Carve\\Ast\\NodeType::' . $this->nodeName(basename($ref['$ref'])),
            $refs,
        )) . ',';
    }

    private function tabSlotTypeList(string $slot): string
    {
        foreach ($this->schema['$defs']['block_extension']['allOf'] as $rule) {
            if (($rule['if']['properties']['name']['const'] ?? null) !== 'carve.tab') {
                continue;
            }
            $refs = $rule['then']['properties']['slots']['properties'][$slot]['items']['oneOf'];
            return implode(",\n        ", array_map(
                fn (array $ref): string => '\\MarkupCarve\\Carve\\Ast\\NodeType::' . $this->nodeName(basename($ref['$ref'])),
                $refs,
            )) . ',';
        }
        throw new RuntimeException('Missing carve.tab slot schema');
    }

    private function emitListValidator(): string
    {
        return $this->header('MarkupCarve\\Carve\\Ast\\Value') . "/**\n * Internal generated-list validator.\n *\n * @internal\n */\n"
            . $this->readTemplate('list-validator.php.tpl');
    }

    private function readTemplate(string $name): string
    {
        $content = file_get_contents($this->root . '/scripts/templates/' . $name);
        if ($content === false) {
            throw new RuntimeException("Missing AST template $name");
        }
        return $content;
    }

    /** @param array<string, scalar|array|null> $schema */
    private function emitClass(string $name, array $schema, string $namespace, ?string $base, ?string $typeBody,
        string $interfaces = ''): string
    {
        if (isset($schema['oneOf'])) {
            return $this->header($namespace) . $this->pendingSurfaceDoc() . "abstract readonly class $name\n{\n}\n";
        }
        if (isset($schema['patternProperties']) && !isset($schema['properties'])) {
            return (new ApiDataGenerator($name, $schema, $this->header($namespace), $this->pendingSurfaceDoc()))->emit();
        }
        if (!isset($schema['properties']) && is_array($schema['additionalProperties'] ?? null)) {
            $item = $this->describe($schema['additionalProperties'], $name . 'Item')['php'];
            $this->mapItems["\\$namespace\\$name"] = $item;

            return (new ApiMapGenerator($name, $schema, $this->header($namespace), $this->pendingSurfaceDoc(), $item))->emit();
        }
        $this->classConstants = [];
        $fields = $this->fields($schema, $name, $typeBody !== null);
        $fixedKind = $namespace === 'MarkupCarve\\Carve\\Ast\\Value'
            ? ($schema['properties']['kind']['const'] ?? null) : null;
        $this->classFields["\\$namespace\\$name"] = $fields;
        $extends = $base === null ? '' : " extends $base";
        $attributed = $typeBody !== null && $this->attributed($fields);
        if ($attributed) {
            $interfaces .= ($interfaces === '' ? ' implements ' : ', ') . '\\MarkupCarve\\Carve\\Ast\\Attributed';
        }
        if ($namespace === 'MarkupCarve\\Carve\\Ast\\Value'
            && in_array($name, ['CarveAnnotation', 'CarveSource', 'CarveStyleRoot', 'CarveStyleNode'], true)) {
            $interfaces = ' implements DataValue';
        }
        $code = $this->header($namespace) . $this->pendingSurfaceDoc() . "final readonly class $name$extends$interfaces\n{\n";
        $code .= implode('', $this->classConstants);
        $code .= $name === 'Document' && $typeBody !== null
            ? "    private \\MarkupCarve\\Carve\\Json\\DocumentContext \$context;\n\n" : '';
        $code = $this->classProperties($code, $fields, $typeBody, $fixedKind);
        [$code, $methods] = $this->classConstructor($code, $name, $schema, $fields, $typeBody, $fixedKind);

        return $this->classMethods($code, $fields, $methods, $typeBody, $attributed, $fixedKind);
    }

    /** @param list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> $fields */
    private function classProperties(string $code, array $fields, ?string $typeBody, ?string $fixedKind): string
    {
        $args = [];
        $params = [];
        foreach ($fields as $field) {
            if ($field['name'] !== 'kind' || $fixedKind === null) {
                $args[] = $field['arg'];
            }
            if ($typeBody !== null && $field['name'] === 'id') {
                // The base node declares `id`; a redeclared property would take a second slot in every node.
                continue;
            }
            if ($field['doc'] !== null) {
                $documented = $field['doc'] . (str_contains($field['php'], 'null') || str_starts_with($field['php'], '?') ? '|null' : '');
                $code .= "    /** @var $documented */\n    public {$field['php']} \${$field['name']};\n\n";
                $parameterType = str_replace('list<', 'array<int, ', $documented);
                $params[] = '     * @param ' . $parameterType . ' $' . $field['name'];
            } else {
                $code .= "    public {$field['php']} \${$field['name']};\n\n";
            }
        }
        if ($params !== []) {
            $code .= "    /**\n" . implode("\n", $params) . "\n     */\n";
        }
        $code .= "    public function __construct(\n";
        foreach ($args as $arg) {
            $code .= "        $arg,\n";
        }
        return $code . "    )\n    {\n";
    }

    /**
     * @param array<string, scalar|array|null> $schema
     * @param list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> $fields
     * @return array{string, list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> >}
     */
    private function classConstructor(
        string $code, string $name, array $schema, array $fields, ?string $typeBody, ?string $fixedKind,
    ): array {
        if (($schema['minProperties'] ?? 0) === 1 && $fields !== []) {
            $empty = array_map(static fn (array $field): string => '$' . $field['name'] . ' === null', $fields);
            $code .= '        if (' . implode(' && ', $empty) . ") {\n"
                . "            throw new \\MarkupCarve\\Carve\\Ast\\CarveNodeError(self::class, '', 'At least one field is required');\n        }\n";
        }
        [$code, $methods] = $this->constructorAssignments($code, $fields, $typeBody, $fixedKind);
        $code .= $name === 'Document' && $typeBody !== null
            ? "        \$this->context = new \\MarkupCarve\\Carve\\Json\\DocumentContext();\n" : '';
        if ($name === 'InlineExtension') {
            $code .= "        \$slots?->assertInline();\n";
        } elseif ($name === 'BlockExtension') {
            $code .= "        if (\$name === 'carve.tab') {\n            \$slots?->assertTab();\n"
                . "        } else {\n            \$slots?->assertBlock();\n        }\n";
        }
        $relations = (new ApiRelations($name, $schema))->emit();
        if ($relations !== '') {
            $trigger = (new ApiRelations($name, $schema))->trigger();
            $code .= $trigger === null
                ? "        \$this->validateRelations();\n"
                : "        if ($trigger) {\n            \$this->validateRelations();\n        }\n";
        }
        return [$code . "    }\n" . $relations, $methods];
    }

    /**
     * @param list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> $fields
     * @return array{string, list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> >}
     */
    private function constructorAssignments(string $code, array $fields, ?string $typeBody, ?string $fixedKind): array
    {
        // Checks run inline: on every node a method call per field costs more than the check itself. Fields past the
        // complexity budget keep a validation method, so a constructor stays under the cap of 15.
        $budget = 14;
        $methods = [];
        foreach ($fields as $field) {
            $value = '$' . $field['name'];
            if ($field['name'] === 'kind' && $fixedKind !== null) {
                $code .= "        \$this->kind = '" . $fixedKind . "';\n";
                continue;
            }
            $cost = $this->checkComplexity($field['checks']);
            if ($cost > 0 && $cost <= $budget) {
                $budget -= $cost;
                foreach ($field['checks'] as $check) {
                    $code .= "        $check\n";
                }
            } elseif ($cost > 0) {
                $methods[] = $field;
                $call = '$this->validate' . $this->name($field['name']) . '(' . $value . ')';
                // A null needs no check: the call is skipped while the budget has room for the condition.
                $nullable = str_starts_with($field['php'], '?') || str_contains($field['php'], 'null');
                $budget -= $nullable && $budget >= 2 ? 2 : 1;
                $value = $nullable && $budget >= 0 ? "$value === null ? null : $call" : $call;
            }
            $code .= $typeBody !== null && $field['name'] === 'id'
                ? "        parent::__construct($value);\n"
                : "        \$this->{$field['name']} = $value;\n";
        }
        return [$code, $methods];
    }

    /**
     * @param list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> $fields
     * @param list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> $methods
     */
    private function classMethods(
        string $code, array $fields, array $methods, ?string $typeBody, bool $attributed, ?string $fixedKind,
    ): string {
        if ($typeBody !== null && str_contains($code, 'private \\MarkupCarve\\Carve\\Json\\DocumentContext $context;')) {
            $code .= "\n    /** @internal */\n    public function context(): \\MarkupCarve\\Carve\\Json\\DocumentContext\n    {\n        return \$this->context;\n    }\n";
            $code .= "\n    /** @return array<string, scalar|object|array|null> */\n    public function __serialize(): array\n"
                . "    {\n        \$fields = get_object_vars(\$this);\n        unset(\$fields['context']);\n\n        return \$fields;\n    }\n";
            $code .= "\n    /** @param array<string, scalar|object|array|null> \$fields */\n    public function __unserialize(array \$fields): void\n"
                . "    {\n        foreach (\$fields as \$name => \$value) {\n            if (\$name !== 'context') {\n"
                . "                \$this->{\$name} = \$value;\n            }\n        }\n"
                . "        \$this->context = new \\MarkupCarve\\Carve\\Json\\DocumentContext();\n    }\n";
        }
        if ($typeBody !== null) {
            $code .= "\n    public function type(): \\MarkupCarve\\Carve\\Ast\\NodeType\n    {\n        $typeBody\n    }\n";
        }
        if ($attributed) {
            $code .= "\n    public function attributes(): ?Attributes\n    {\n        return \$this->attrs;\n    }\n"
                . "\n    public function nodeData(): ?NodeData\n    {\n        return \$this->data;\n    }\n";
        }
        foreach ($fields as $field) {
            if ($field['name'] !== 'kind' || $fixedKind === null) {
                $code .= $this->withMethod($fields, $field, $fixedKind !== null);
            }
        }
        if ($typeBody !== null) {
            foreach ($fields as $field) {
                if ($field['name'] === 'children' && $field['doc'] !== null) {
                    $nullable = str_starts_with($field['php'], '?') || str_contains($field['php'], 'null');
                    $code .= (new ApiChildMethod($field['doc'], $nullable))->emit();
                }
            }
        }
        foreach ($methods as $field) {
            $code .= $this->validationMethod($field);
        }
        return $code . "}\n";
    }

    /**
     * A node kind with authored attributes and namespaced data, which the `Attributed` edits reach.
     *
     * @param list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> $fields
     */
    private function attributed(array $fields): bool
    {
        $types = array_column($fields, 'php', 'name');

        return preg_match('~^\?(?:\\\\.*\\\\)?Attributes$~', $types['attrs'] ?? '') === 1
            && preg_match('~^\?(?:\\\\.*\\\\)?NodeData$~', $types['data'] ?? '') === 1;
    }

    /**
     * The decision points the checks add to the method they are emitted in, as the complexity sniff counts them.
     *
     * @param list<string> $checks
     */
    private function checkComplexity(array $checks): int
    {
        return (int) preg_match_all('/\bif \(|\bforeach \(|&&|\|\||\?\?|\?->|(?<![?:])\?(?![?>-])/', implode("\n", $checks));
    }

    /**
     * @param array{name: string, php: string, doc: ?string, arg: string, checks: list<string>} $field
     */
    private function validationMethod(array $field): string
    {
        $name = $field['name'];
        $code = "\n";
        if ($field['doc'] !== null) {
            $documented = str_replace('list<', 'array<int, ', $field['doc']);
            $nullable = str_starts_with($field['php'], '?') || str_contains($field['php'], 'null');
            $outputType = $field['doc'] . ($nullable ? '|null' : '');
            $code .= "    /**\n     * @param $documented" . ($nullable ? '|null' : '')
                . " \$$name\n     * @return $outputType\n     */\n";
        }
        $code .= '    private function validate' . $this->name($name) . "({$field['php']} \$$name): {$field['php']}\n    {\n";
        foreach ($field['checks'] as $check) {
            $code .= "        $check\n";
        }
        return $code . "\n        return \$$name;\n    }\n";
    }

    /**
     * @param list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}> $fields
     * @param array{name: string, php: string, doc: ?string, arg: string, checks: list<string>} $changed
     */
    private function withMethod(array $fields, array $changed, bool $fixedKind): string
    {
        $name = $changed['name'];
        $method = 'with' . $this->name($name);
        $code = "\n";
        if ($changed['doc'] !== null) {
            $documented = str_replace('list<', 'array<int, ', $changed['doc']);
            $nullable = str_starts_with($changed['php'], '?') || str_contains($changed['php'], 'null');
            $code .= "    /**\n     * @param $documented" . ($nullable ? '|null' : '') . " \$$name\n     */\n";
        }
        $code .= "    public function $method({$changed['php']} \$$name): self\n    {\n        return new self(\n";
        foreach ($fields as $field) {
            if ($fixedKind && $field['name'] === 'kind') {
                continue;
            }
            $value = $field['name'] === $name ? '$' . $name : '$this->' . $field['name'];
            $code .= "            {$field['name']}: $value,\n";
        }
        return $code . "        );\n    }\n";
    }

    /** @param array<string, scalar|array|null> $schema
     *  @return list<array{name: string, php: string, doc: ?string, arg: string, checks: list<string>}>
     */
    private function fields(array $schema, string $owner, bool $node): array
    {
        $properties = $schema['properties'] ?? [];
        $required = $schema['required'] ?? [];
        $names = [...array_values(array_intersect($required, array_keys($properties))),
            ...array_values(array_diff(array_keys($properties), $required))];
        if ($node && in_array('id', $names, true) && !in_array('id', $required, true)) {
            // The 3.0 core `id` (C2-A-224) goes last so positional constructor calls written before it keep their meaning.
            $names = [...array_values(array_diff($names, ['id'])), 'id'];
        }
        $fields = [];
        foreach ($names as $name) {
            if ($node && $name === 'type') {
                continue;
            }
            $shape = $properties[$name];
            $info = $this->describe($shape, $owner . $this->name($name), $name);
            $optional = !in_array($name, $required, true);
            $php = $optional ? (str_contains($info['php'], '|') ? $info['php'] . '|null' : '?' . $info['php']) : $info['php'];
            $default = $owner === 'Document' && $name === 'astVersion'
                ? ' = \\MarkupCarve\\Carve\\Ast\\AstVersion::CURRENT'
                : ($optional ? ' = null' : '');
            $arg = "$php \$$name" . $default;
            $checks = $this->checks($name, $shape, $info, $optional);
            $fields[] = ['name' => $name, 'php' => $php, 'doc' => $info['doc'], 'arg' => $arg, 'checks' => $checks];
        }
        return $fields;
    }

    /** @param array<string, scalar|array|null> $schema
     *  @return array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>}
     */
    private function describe(array $schema, string $owner, string $field = ''): array
    {
        if (isset($schema['$ref'])) {
            $ref = $schema['$ref'];
            $class = $this->name(basename($ref));
            if (str_starts_with($ref, '#/$defs/')) {
                return $this->info('\\MarkupCarve\\Carve\\Ast\\Node\\' . $this->nodeName(basename($ref)));
            }
            return $this->describeDefinition($class);
        }
        if (isset($schema['oneOf']) || isset($schema['anyOf'])) {
            return $this->describeUnion($schema['oneOf'] ?? $schema['anyOf'], $owner);
        }
        if (isset($schema['const'])) {
            return $this->info(get_debug_type($schema['const']));
        }
        if (isset($schema['enum'])) {
            $values = $schema['enum'];

            return $this->info(is_string($values[0]) ? $this->enums->type($values, $owner, $field) : get_debug_type($values[0]));
        }
        return match ($schema['type'] ?? null) {
            'string' => $this->info('string'),
            'integer' => $this->info('int'),
            'number' => $this->info('float'),
            'boolean' => $this->info('bool'),
            'array' => $this->describeList($schema, $owner),
            'object' => $this->describeObject($schema, $owner, $field),
            default => $this->unconstrainedValue($schema, $owner),
        };
    }

    /**
     * @param array<string, scalar|array|null> $schema
     * @return array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>}
     */
    private function unconstrainedValue(array $schema, string $owner): array
    {
        if (($schema['not']['type'] ?? null) === 'null') {
            return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\JsonValue');
        }
        if (array_diff(array_keys($schema), ['$comment', 'description']) !== []) {
            throw new RuntimeException("Unsupported schema construct in $owner");
        }
        return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\JsonValue');
    }

    /** @return array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>} */
    private function info(string $php, ?string $doc = null, ?string $item = null, array $nodeTypes = []): array
    {
        return compact('php', 'doc', 'item', 'nodeTypes');
    }

    /** @return array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>} */
    private function describeDefinition(string $name): array
    {
        $definition = $this->schema['definitions'][lcfirst($name)] ?? null;
        if (!is_array($definition)) {
            throw new RuntimeException("Unknown schema definition $name");
        }
        $name = ApiValueNames::of($name);
        $this->records[$name] ??= ['schema' => $definition];
        return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\' . $name);
    }

    /** @param list<array<string, scalar|array|null>> $options
     *  @return array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>}
     */
    private function describeUnion(array $options, string $owner): array
    {
        $refs = array_column($options, '$ref');
        if (count($refs) === count($options) && $refs !== []) {
            $kinds = array_map(static fn (string $ref): string => basename($ref), $refs);
            $allBlocks = count(array_diff($kinds, array_keys($this->blocks))) === 0;
            $allInlines = count(array_diff($kinds, array_keys($this->inlines))) === 0;
            $dual = count(array_intersect($kinds, array_keys(array_intersect_key($this->blocks, $this->inlines)))) > 0;
            $base = 'Node';
            if ($allBlocks && !$allInlines) {
                $base = $dual ? 'BlockContent' : 'BlockNode';
            } elseif ($allInlines && !$allBlocks) {
                $base = $dual ? 'InlineContent' : 'InlineNode';
            }
            return $this->info('\\MarkupCarve\\Carve\\Ast\\' . $base, null, null, $kinds);
        }
        $objectVariants = array_filter($options, static fn (array $option): bool => isset($option['properties']['kind']['const']));
        if (count($objectVariants) === count($options)) {
            $base = ApiValueNames::of($owner);
            $this->records[$base] ??= ['schema' => ['oneOf' => $options]];
            foreach ($options as $option) {
                $variant = ApiValueNames::of($owner . $this->name($option['properties']['kind']['const']));
                $this->records[$variant] ??= ['schema' => $option, 'base' => $base];
            }
            return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\' . $base);
        }
        $described = array_map(fn (array $option): array => $this->describe($option, $owner), $options);
        $types = array_map(static fn (array $info): string => $info['php'], $described);
        $types = array_unique($types);
        if (count($types) === 1) {
            return $this->info($types[0]);
        }
        $docs = array_map(static fn (array $info): string => $info['doc'] ?? $info['php'], $described);
        return $this->info(implode('|', $types), str_replace('list<', 'array<int, ', implode('|', $docs)));
    }

    /** @param array<string, scalar|array|null> $schema
     *  @return array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>}
     */
    private function describeList(array $schema, string $owner): array
    {
        if (isset($schema['prefixItems'])) {
            $parts = array_map(fn (array $part): string => $this->describe($part, $owner . 'Part')['php'], $schema['prefixItems']);
            return $this->info('array', 'array{' . implode(', ', $parts) . '}', null);
        }
        if (!is_array($schema['items'] ?? null)) {
            throw new RuntimeException("Unsupported array items in $owner");
        }
        $item = $this->describe($schema['items'], $owner . 'Item');
        return $this->info('array', 'list<' . ($item['doc'] ?? $item['php']) . '>', $item['php'], $item['nodeTypes']);
    }

    /** @param array<string, scalar|array|null> $schema
     *  @return array{php: string, doc: ?string, item: ?string, nodeTypes: list<string>}
     */
    private function describeObject(array $schema, string $owner, string $field): array
    {
        if ($field === 'slots') {
            return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\NodeSlots');
        }
        if ($field === 'data' && isset($schema['patternProperties'])) {
            $style = basename($schema['patternProperties']['^carve\\.style$']['$ref']);
            $name = $style === 'carveStyleRoot' ? 'DocumentData' : 'NodeData';
            $this->records[$name] ??= ['schema' => $schema];
            return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\' . $name);
        }
        if (is_array($schema['additionalProperties'] ?? null) && !isset($schema['properties'])) {
            $name = ApiValueNames::of($owner);
            $this->records[$name] ??= ['schema' => $schema];
            return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\' . $name);
        }
        if (!isset($schema['properties']) || $schema['properties'] === []) {
            return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\JsonValue');
        }
        $name = match ($field) {
            'attrs' => 'Attributes',
            'pos' => 'Position',
            default => $owner,
        };
        if (str_ends_with($owner, 'SegmentsItem') && $schema === $this->schema['$defs']['heading']['properties']['pos']) {
            $name = 'Position';
        }
        if (isset($this->records[$name]) && $this->records[$name]['schema'] !== $schema) {
            $name = $owner;
        }
        $name = ApiValueNames::of($name);
        $this->records[$name] ??= ['schema' => $schema];
        return $this->info('\\MarkupCarve\\Carve\\Ast\\Value\\' . $name);
    }


}

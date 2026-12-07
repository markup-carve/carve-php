<?php

declare(strict_types=1);

/**
 * Emits `ChildSlot` and `ChildListRewriter` from the pinned slot paths and the field types of the generated classes.
 */
final class ApiRewriterGenerator
{
    private const AST = '\\MarkupCarve\\Carve\\Ast\\';

    private const NAMESPACE = 'MarkupCarve\\Carve\\Ast';

    private const NODE_TYPES = [self::AST . 'Node', self::AST . 'BlockContent', self::AST . 'InlineContent'];

    /** Dispatch arms per method, so a dispatch method with its default arm stays at the complexity cap of 15. */
    private const ARMS = 13;

    /** Characters of a parameter union, so the formatted signature stays under the line limit of 140. */
    private const UNION_WIDTH = 120;

    /** Characters of a call on one line, so an assignment with it stays under the line limit of 140. */
    private const CALL_WIDTH = 100;

    /** @var array<string, string> Slot path to enum case. */
    private array $cases = [];

    /** @var array<string, string> Helper method name to its code. */
    private array $helpers = [];

    /** @var array<string, true> Helpers the rewriter calls. */
    private array $exposed = [];

    /** @var array<string, string> Helper method name to the trie it was emitted for, so shared records agree. */
    private array $helperShapes = [];

    /**
     * @param array<string, list<string>> $paths Node kind to its slot paths, in walk order.
     * @param array<string, array<string, string>> $recursive The `recursive.metadataValue` rule of node-slots.json.
     * @param array<string, string> $nodeClasses Node kind to its generated class name.
     * @param array<string, list<array{name: string, php: string, doc: ?string}>> $fields Class name to its fields.
     * @param array<string, string> $mapItems Map class name to its item class.
     */
    public function __construct(
        private readonly array $paths,
        private readonly array $recursive,
        private readonly array $nodeClasses,
        private readonly array $fields,
        private readonly array $mapItems,
        private readonly string $header,
    ) {
    }

    /** @return array<string, string> Relative path to code. */
    public function emit(): array
    {
        $groups = [];
        foreach ($this->paths as $kind => $paths) {
            $class = self::AST . 'Generated\\' . $this->nodeClasses[$kind];
            $body = $this->ownerBody($class, $this->trie($paths, ''), '$node', false);
            $groups[$body][] = $class;
        }
        $methods = '';
        $arms = [];
        foreach ($this->chunks($groups) as [$body, $classes]) {
            $name = 'rewrite' . $this->short($classes[0]) . (count($classes) > 1 ? 'Shape' : '');
            $return = count($classes) === 1 ? $classes[0] : self::AST . 'Node';
            $union = implode('|', $classes);
            $width = strlen("    private function $name(" . implode('|', array_map($this->short(...), $classes)) . ' $node): ')
                + strlen($this->short($return));
            $signature = $width > 140
                ? "(\n        $union \$node,\n    ): $return {\n"
                : "($union \$node): $return\n    {\n";
            $methods .= "\n    private function $name$signature$body    }\n";
            foreach ($classes as $class) {
                $arms[] = "\$node instanceof $class => \$this->$name(\$node),";
            }
        }

        ksort($this->helpers);
        foreach (array_keys($this->exposed) as $name) {
            $this->helpers[$name] = str_replace("private function $name(", "public function $name(", $this->helpers[$name]);
        }

        return [
            'src/Ast/ChildSlot.php' => $this->emitSlots(),
            'src/Ast/ChildListRewriter.php' => $this->fill('child-list-rewriter.php.tpl', $this->dispatch($arms) . $methods),
            'src/Ast/ChildListRecords.php' => $this->fill('child-list-records.php.tpl', implode('', $this->helpers)),
        ];
    }

    /**
     * Splits each shape into unions that fit the line limit once the formatter imports the class names.
     *
     * @param array<string, list<string>> $groups
     *
     * @return list<array{string, list<string>}>
     */
    private function chunks(array $groups): array
    {
        $chunks = [];
        foreach ($groups as $body => $classes) {
            $chunk = [];
            $width = 0;
            foreach ($classes as $class) {
                $width += strlen($this->short($class)) + 1;
                if ($chunk !== [] && $width > self::UNION_WIDTH) {
                    $chunks[] = [$body, $chunk];
                    $chunk = [];
                    $width = strlen($this->short($class)) + 1;
                }
                $chunk[] = $class;
            }
            $chunks[] = [$body, $chunk];
        }

        return $chunks;
    }

    private function emitSlots(): string
    {
        $code = $this->header . "/**\n * A child list a node can hold, named by its pinned slot path.\n *\n * @internal\n */\n"
            . "enum ChildSlot: string\n{\n";
        foreach ($this->cases as $path => $case) {
            $code .= "    case $case = " . var_export($path, true) . ";\n";
        }

        return $code . "}\n";
    }

    private function fill(string $name, string $methods): string
    {
        $template = file_get_contents(__DIR__ . '/templates/' . $name);
        if ($template === false) {
            throw new RuntimeException("Missing AST template $name");
        }

        [$uses, $body] = $this->imports(str_replace('@@METHODS@@', rtrim($methods), $template));
        $namespace = 'namespace ' . self::NAMESPACE . ";\n\n";

        return str_replace($namespace, $namespace . $uses, $this->header) . $body;
    }

    /**
     * Imports every fully qualified class name in code, as the formatter would. Done here so the formatter has no line to
     * shorten: its fixers run in an order that differs between machines, and a signature it wraps before importing the
     * names stays wrapped.
     *
     * @return array{string, string} The use statements and the code with short names.
     */
    private function imports(string $code): array
    {
        $uses = [];
        $body = '';
        foreach (array_slice(token_get_all('<?php ' . $code), 1) as $token) {
            if (!is_array($token) || $token[0] !== T_NAME_FULLY_QUALIFIED) {
                $body .= is_array($token) ? $token[1] : $token;

                continue;
            }
            $name = ltrim($token[1], '\\');
            $short = $this->short('\\' . $name);
            if (isset($uses[$short]) && $uses[$short] !== $name) {
                throw new RuntimeException("Generated rewriter imports two classes named $short");
            }
            $uses[$short] = $name;
            $body .= $short;
        }
        $imports = array_filter($uses, static fn (string $name): bool => !str_starts_with($name, self::NAMESPACE . '\\')
            || str_contains(substr($name, strlen(self::NAMESPACE) + 1), '\\'));
        sort($imports, SORT_STRING);

        return [$imports === [] ? '' : 'use ' . implode(";\nuse ", $imports) . ";\n\n", $body];
    }

    /**
     * @param list<string> $arms
     */
    private function dispatch(array $arms): string
    {
        $chunks = array_chunk($arms, self::ARMS);
        $code = '';
        foreach ($chunks as $index => $chunk) {
            $name = $index === 0 ? 'rewrite' : 'dispatch' . $index;
            $default = isset($chunks[$index + 1])
                ? '$this->dispatch' . ($index + 1) . '($node)'
                : 'throw new \\InvalidArgumentException(\'Unknown node class \' . $node::class)';
            $doc = $index === 0
                ? "    /**\n     * Returns the node with every child list below it rewritten; the node itself when nothing changed.\n"
                    . "     *\n     * @param \\MarkupCarve\\Carve\\Ast\\Node \$node\n     */\n"
                : '';
            $visibility = $index === 0 ? 'public' : 'private';
            $code .= "\n$doc    $visibility function $name(" . self::AST . 'Node $node): ' . self::AST . "Node\n    {\n"
                . "        return match (true) {\n            " . implode("\n            ", $chunk)
                . "\n            default => $default,\n        };\n    }\n";
        }

        return $code;
    }

    /**
     * @param list<string> $paths
     *
     * @return array<string, array<string, mixed>|true> Segment to its sub-trie, or true where a path ends.
     */
    private function trie(array $paths, string $prefix): array
    {
        $trie = [];
        $last = null;
        foreach ($paths as $path) {
            $parts = explode('.', $path, 2);
            if ($parts[0] !== $last && isset($trie[$parts[0]])) {
                throw new RuntimeException("Slot paths under $prefix{$parts[0]} are not contiguous");
            }
            $last = $parts[0];
            $this->cases[$prefix . $path] ??= $this->caseName($prefix . $path);
            $trie[$parts[0]] = isset($parts[1]) ? [...($trie[$parts[0]] ?? []), $parts[1]] : true;
        }
        foreach ($trie as $segment => $rest) {
            if (is_array($rest)) {
                $trie[$segment] = $this->trie($rest, $prefix . $segment . '.');
            }
        }

        return $trie;
    }

    private function caseName(string $path): string
    {
        return str_replace(' ', '', ucwords(str_replace(['.', '*'], ' ', $path)));
    }

    /**
     * @param array<string, array<string, mixed>|true> $trie
     */
    private function ownerBody(string $class, array $trie, string $var, bool $inRecords, string $prefix = ''): string
    {
        $compute = '';
        $apply = '';
        foreach ($trie as $name => $rest) {
            $field = $this->field($class, $name);
            $read = $var . '->' . $name;
            $value = $this->value($field, $rest, $read, $prefix . $name, $inRecords);
            $compute .= "        \$$name = $value;\n";
            $apply .= "        if (\$$name !== $read) {\n            $var = $var" . '->with' . ucfirst($name) . "(\$$name);\n        }\n";
        }

        $parts = array_filter([$compute, $apply]);

        return implode("\n", $parts) . ($parts === [] ? '' : "\n") . "        return $var;\n";
    }

    /**
     * @param array{name: string, php: string, doc: ?string} $field
     * @param array<string, array<string, mixed>|true>|true $rest
     */
    private function value(array $field, array|true $rest, string $read, string $path, bool $inRecords): string
    {
        $own = $inRecords ? '$this->rewriter->' : '$this->';
        $records = $inRecords ? '$this->' : '$this->records->';
        $type = ltrim(str_replace('|null', '', $field['php']), '?');
        $nullable = $type !== $field['php'];
        $element = $field['doc'] !== null && str_starts_with($field['doc'], 'list<') ? substr($field['doc'], 5, -1) : null;
        if ($type === self::AST . 'Value\\NodeSlots' && $rest === ['*' => true]) {
            return "{$own}slots($read, ChildSlot::{$this->cases[$path . '.*']}, " . substr($read, 0, (int) strrpos($read, '->')) . '->name)';
        }
        if ($rest === true && $element !== null && $this->isNode($element)) {
            return $this->call($own . ($nullable ? 'optionalList' : 'list'), [$read, 'ChildSlot::' . $this->cases[$path], "$element::class"]);
        }
        if ($rest === true && $this->isNode($type)) {
            return "{$own}one($read, ChildSlot::{$this->cases[$path]}, $type::class)";
        }
        $helper = $this->helper($type, $element, $rest, $path);
        if (!$inRecords) {
            $this->exposed[$helper] = true;
        }
        if ($nullable && is_array($rest) && isset($this->fields[$type])) {
            return "$read === null\n            ? null\n            : $records$helper($read)";
        }

        return $records . $helper . "($read)";
    }

    /**
     * @param array<string, array<string, mixed>|true>|true $rest
     */
    private function helper(string $type, ?string $element, array|true $rest, string $path): string
    {
        if (is_array($rest) && isset($this->mapItems[$type]) && $rest === ['*' => true]) {
            return $this->mapHelper($type, $path . '.*');
        }
        if (is_array($rest) && $element !== null && array_keys($rest) === ['*'] && is_array($rest['*'])) {
            return $this->listHelper($element, $rest['*'], $path . '.*.');
        }
        if (is_array($rest) && isset($this->fields[$type])) {
            return $this->recordHelper($type, $rest, $path . '.');
        }
        throw new RuntimeException("Unsupported slot path $path");
    }

    /**
     * A call on one line, or one argument per line where the line would pass the limit once names are imported.
     *
     * @param list<string> $arguments
     */
    private function call(string $callee, array $arguments): string
    {
        $short = static fn (string $argument): string => (string) preg_replace('/\\\\(?:[A-Za-z]+\\\\)+/', '', $argument);
        $line = $callee . '(' . implode(', ', $arguments) . ')';
        if (strlen($short($line)) <= self::CALL_WIDTH) {
            return $line;
        }

        return $callee . "(\n            " . implode(",\n            ", $arguments) . ",\n        )";
    }

    private function isNode(string $type): bool
    {
        return in_array($type, self::NODE_TYPES, true) || str_starts_with($type, self::AST . 'Generated\\');
    }

    /** @return array{name: string, php: string, doc: ?string} */
    private function field(string $class, string $name): array
    {
        foreach ($this->fields[$class] ?? [] as $field) {
            if ($field['name'] === $name) {
                return $field;
            }
        }
        throw new RuntimeException("$class has no slot field $name");
    }

    /**
     * @param array<string, array<string, mixed>|true> $trie
     */
    private function recordHelper(string $class, array $trie, string $prefix): string
    {
        $name = 'rewrite' . $this->short($class);
        $body = $this->ownerBody($class, $trie, '$value', true, $prefix);
        $this->remember($name, $body);
        $this->helpers[$name] ??= "\n    private function $name($class \$value): $class\n    {\n$body    }\n";

        return $name;
    }

    /**
     * @param array<string, array<string, mixed>|true> $trie
     */
    private function listHelper(string $class, array $trie, string $prefix): string
    {
        $item = $this->recordHelper($class, $trie, $prefix);
        $name = $item . 'List';
        $this->helpers[$name] ??= "\n    /**\n     * @param list<$class>|null \$items\n     *\n"
            . "     * @return list<$class>|null\n     */\n"
            . "    private function $name(?array \$items): ?array\n    {\n"
            . "        if (\$items === null) {\n            return null;\n        }\n"
            . "        \$rewritten = array_map(\$this->$item(...), \$items);\n\n"
            . "        return \$rewritten === \$items ? \$items : \$rewritten;\n    }\n";

        return $name;
    }

    private function mapHelper(string $class, string $path): string
    {
        if ($this->mapItems[$class] !== self::AST . 'Value\\MetadataValue') {
            throw new RuntimeException("Unsupported map slot $path");
        }
        $this->metadataValueHelper();
        $name = 'rewrite' . $this->short($class);
        $this->helpers[$name] ??= "\n    private function $name(?$class \$value): ?$class\n    {\n"
            . "        if (\$value === null) {\n            return null;\n        }\n"
            . "        \$items = \$this->metadataValues(\$value->items, ChildSlot::{$this->cases[$path]});\n\n"
            . "        return \$items === \$value->items ? \$value : new $class(\$items);\n    }\n";

        return $name;
    }

    /**
     * Emits the metadata value recursion of node-slots.json: node lists in `nodeSlots`, nested values in `valueSlots`.
     */
    private function metadataValueHelper(): void
    {
        if (isset($this->helpers['metadataValue'])) {
            return;
        }
        $base = self::AST . 'Value\\MetadataValue';
        $branches = '';
        foreach ($this->recursive['order'] as $kind) {
            $class = $base . str_replace(' ', '', ucwords($kind));
            $field = $this->field($class, 'value');
            $branches .= "        if (\$value instanceof $class) {\n"
                . $this->metadataBranch($kind, $field)
                . "\n            return \$rewritten === \$value->value ? \$value : \$value->withValue(\$rewritten);\n        }\n";
        }
        $this->helpers['metadataValue'] = "\n    private function metadataValue($base \$value, ChildSlot \$slot): $base\n    {\n"
            . "$branches\n        return \$value;\n    }\n";
    }

    /**
     * @param array{name: string, php: string, doc: ?string} $field
     */
    private function metadataBranch(string $kind, array $field): string
    {
        $base = self::AST . 'Value\\MetadataValue';
        if (($this->recursive['nodeSlots'][$kind] ?? null) === 'value') {
            $element = substr((string) $field['doc'], 5, -1);

            return "            \$rewritten = \$this->rewriter->list(\$value->value, \$slot, $element::class);\n";
        }
        $shape = $this->recursive['valueSlots'][$kind] ?? null;
        if ($shape === 'value[]' && $field['doc'] === "list<$base>") {
            return "            \$rewritten = array_map(fn ($base \$item): $base => \$this->metadataValue(\$item, \$slot), \$value->value);\n";
        }
        $map = ltrim($field['php'], '?');
        if ($shape === 'value.*' && ($this->mapItems[$map] ?? null) === $base) {
            return "            \$items = \$this->metadataValues(\$value->value->items, \$slot);\n"
                . "            \$rewritten = \$items === \$value->value->items ? \$value->value : new $map(\$items);\n";
        }
        throw new RuntimeException("Unsupported metadata value kind $kind");
    }

    private function remember(string $name, string $shape): void
    {
        if (isset($this->helperShapes[$name]) && $this->helperShapes[$name] !== $shape) {
            throw new RuntimeException("$name is reached through slot paths of different shapes");
        }
        $this->helperShapes[$name] = $shape;
    }

    private function short(string $class): string
    {
        return substr($class, (int) strrpos($class, '\\') + 1);
    }
}

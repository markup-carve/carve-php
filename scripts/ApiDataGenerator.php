<?php

declare(strict_types=1);

/** Emits a typed container for the schema's namespaced node data. */
final class ApiDataGenerator
{
    /** @param array<string, scalar|array|null> $schema */
    public function __construct(
        private readonly string $name,
        private readonly array $schema,
        private readonly string $header,
        private readonly string $surfaceDoc,
    ) {
    }

    public function emit(): string
    {
        $patterns = $this->schema['patternProperties'];
        $style = $this->valueType($patterns['^carve\\.style$']);
        $source = $this->valueType($patterns['^carve\\.source$']);
        $annotation = $this->valueType($patterns['^carve\\.annotation$']);
        $namespacePattern = array_key_first($patterns);
        $regex = var_export('~' . str_replace('~', '\\~', $namespacePattern) . '~uD', true);
        $name = $this->name;
        return $this->header . $this->surfaceDoc . <<<PHP
final readonly class $name
{
    /** @var array<string, DataValue> */
    public array \$items;

    /**
     * @param array<string, DataValue> \$items
     *
     * @throws \\MarkupCarve\\Carve\\Ast\\CarveNodeError
     */
    public function __construct(array \$items)
    {
        foreach (\$items as \$key => \$value) {
            \$valid = preg_match($regex, \$key) === 1 && match (\$key) {
                'carve.annotation' => \$value instanceof $annotation,
                'carve.source' => \$value instanceof $source,
                'carve.style' => \$value instanceof $style,
                default => \$value instanceof JsonValue,
            };
            if (!\$valid) {
                throw new \\MarkupCarve\\Carve\\Ast\\CarveNodeError(self::class, \$key, 'Invalid namespaced data');
            }
        }
        \$this->items = \$items;
    }
}
PHP;
    }

    /** @param array<string, scalar|array|null> $schema */
    private function valueType(array $schema): string
    {
        $name = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', basename($schema['$ref']))));
        return $name;
    }
}

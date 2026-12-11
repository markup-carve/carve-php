<?php

declare(strict_types=1);

/** Emits a typed value object for a JSON schema map. */
final class ApiMapGenerator
{
    /** @param array<string, scalar|array|null> $schema */
    public function __construct(
        private readonly string $name,
        private readonly array $schema,
        private readonly string $header,
        private readonly string $surfaceDoc,
        private readonly string $type,
    ) {
    }

    public function emit(): string
    {
        $pattern = $this->schema['propertyNames']['pattern'] ?? null;
        $minLength = $this->schema['propertyNames']['minLength'] ?? null;
        $regex = 'null';
        if ($pattern !== null) {
            $regex = var_export('~' . str_replace('~', '\\~', $pattern) . '~uD', true);
        }
        $minimum = $minLength ?? 0;
        $limit = $this->schema['maxProperties'] ?? PHP_INT_MAX;
        $name = $this->name;
        $type = $this->type;
        return $this->header . $this->surfaceDoc . <<<PHP
final readonly class $name
{
    /** @var array<array-key, $type> */
    public array \$items;

    /**
     * @param array<array-key, $type> \$items
     *
     * @throws \\MarkupCarve\\Carve\\Ast\\CarveNodeError
     */
    public function __construct(array \$items)
    {
        ListValidator::map(self::class, \$items, $type::class, $regex, $minimum, $limit);
        \$this->items = \$items;
    }
}
PHP;
    }
}

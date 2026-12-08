final class ListValidator
{
    /**
     * @param array<array-key, object> $items
     * @param class-string $type
     */
    public static function map(array $items, string $type, ?string $pattern, int $minLength, int $maxProperties): void
    {
        if (count($items) > $maxProperties) {
            throw new \InvalidArgumentException('Too many map entries');
        }
        foreach ($items as $key => $value) {
            $name = (string) $key;
            if (strlen($name) < $minLength
                || ($pattern !== null && preg_match($pattern, $name) !== 1) || !is_a($value, $type)) {
                throw new \InvalidArgumentException('Invalid map entry');
            }
        }
    }

    /**
     * @param iterable<array-key, scalar|object|array<array-key, scalar|object|null>|null> $items
     * @param list<\MarkupCarve\Carve\Ast\NodeType|string> $allowed
     */
    public static function elements(
        iterable $items,
        string $expected,
        array $allowed = [],
        ?\MarkupCarve\Carve\Ast\Enum\SnippetMode $forbiddenSnippetMode = null,
        ?string $tupleKeyPattern = null,
        ?int $itemMinLength = null,
        ?string $itemPattern = null,
    ): void
    {
        foreach ($items as $item) {
            $type = get_debug_type($item);
            $valid = match ($expected) {
                'float' => $type === 'float' || $type === 'int',
                'array', 'string', 'int', 'bool' => $type === $expected,
                default => is_a($type, $expected, true),
            };
            if (!$valid) {
                throw new \InvalidArgumentException('Invalid list element');
            }
            $identity = $item instanceof \MarkupCarve\Carve\Ast\Node ? $item->type() : $item;
            if ($allowed !== [] && !in_array($identity, $allowed, true)) {
                throw new \InvalidArgumentException('Invalid list value');
            }
            if ($item instanceof \MarkupCarve\Carve\Ast\Generated\SnippetUse && $item->mode === $forbiddenSnippetMode) {
                throw new \InvalidArgumentException('Invalid snippet mode in slot');
            }
            if ($tupleKeyPattern !== null && (!is_array($item) || count($item) !== 2 || !array_is_list($item))) {
                throw new \InvalidArgumentException('Invalid attribute pair');
            }
            if ($tupleKeyPattern !== null && (get_debug_type($item[0]) !== 'string' || get_debug_type($item[1]) !== 'string'
                || (is_string($item[0]) && preg_match($tupleKeyPattern, $item[0]) !== 1))) {
                throw new \InvalidArgumentException('Invalid attribute pair');
            }
            if ($itemMinLength !== null && (!is_string($item) || strlen($item) < $itemMinLength)) {
                throw new \InvalidArgumentException('Invalid list item length');
            }
            if ($itemPattern !== null && (!is_string($item) || preg_match($itemPattern, $item) !== 1)) {
                throw new \InvalidArgumentException('Invalid list item pattern');
            }
        }
    }
}

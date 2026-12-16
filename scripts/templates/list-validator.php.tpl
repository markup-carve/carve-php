final class ListValidator
{
    /**
     * @param class-string $owner The value class that checks the map, for the error.
     * @param array<array-key, object> $items
     * @param class-string $type
     */
    public static function map(string $owner, array $items, string $type, ?string $pattern, int $minLength, int $maxProperties): void
    {
        if (count($items) > $maxProperties) {
            throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, '', 'Too many map entries');
        }
        foreach ($items as $key => $value) {
            $name = (string) $key;
            if (strlen($name) < $minLength
                || ($pattern !== null && preg_match($pattern, $name) !== 1) || !is_a($value, $type)) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, $name, 'Invalid map entry');
            }
        }
    }

    /**
     * @param class-string $owner The class whose field holds the list, for the error.
     * @param string $field
     * @param iterable<array-key, scalar|object|array<array-key, scalar|object|null>|null> $items
     * @param list<\MarkupCarve\Carve\Ast\NodeType|string> $allowed
     */
    public static function elements(
        string $owner,
        string $field,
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
                throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, $field, 'Invalid list element');
            }
            $identity = $item instanceof \MarkupCarve\Carve\Ast\Node ? $item->type() : $item;
            if ($allowed !== [] && !in_array($identity, $allowed, true) && !\MarkupCarve\Carve\Ast\DeferredDefinitions::allows($field, $expected, $item)) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, $field, 'Invalid list value');
            }
            if ($item instanceof \MarkupCarve\Carve\Ast\Node\SnippetUse && $item->mode === $forbiddenSnippetMode) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, $field, 'Invalid snippet mode in slot');
            }
            if ($tupleKeyPattern !== null && (!is_array($item) || count($item) !== 2 || !array_is_list($item))) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, $field, 'Invalid attribute pair');
            }
            if ($tupleKeyPattern !== null && (get_debug_type($item[0]) !== 'string' || get_debug_type($item[1]) !== 'string'
                || (is_string($item[0]) && preg_match($tupleKeyPattern, $item[0]) !== 1))) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, $field, 'Invalid attribute pair');
            }
            if ($itemMinLength !== null && (!is_string($item) || strlen($item) < $itemMinLength)) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, $field, 'Invalid list item length');
            }
            if ($itemPattern !== null && (!is_string($item) || preg_match($itemPattern, $item) !== 1)) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError($owner, $field, 'Invalid list item pattern');
            }
        }
    }
}

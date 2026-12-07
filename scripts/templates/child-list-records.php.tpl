/**
 * The child lists inside value records (metadata, locators, metadata values), for `ChildListRewriter`.
 *
 * @internal
 */
final readonly class ChildListRecords
{
    public function __construct(private ChildListRewriter $rewriter)
    {
    }

    /**
     * Visits map entries in code point order of their keys, as the walk does, and keeps their stored order.
     *
     * @param array<array-key, \MarkupCarve\Carve\Ast\Value\MetadataValue> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return array<array-key, \MarkupCarve\Carve\Ast\Value\MetadataValue>
     */
    private function metadataValues(array $items, ChildSlot $slot): array
    {
        if ($this->rewriter->skips($slot)) {
            return $items;
        }
        $keys = array_keys($items);
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            $items[$key] = $this->metadataValue($items[$key], $slot);
        }

        return $items;
    }
@@METHODS@@
}

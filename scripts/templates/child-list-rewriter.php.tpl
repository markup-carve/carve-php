/**
 * Readonly path copies of every child list below a node, in pinned slot order.
 *
 * The edit sees each list before the nodes in it. Nodes and records are copied with `with...()` only where a list
 * below them changed, so an unchanged subtree keeps its identity.
 *
 * @internal
 */
final readonly class ChildListRewriter
{
    /**
     * @var array<string, true>
     */
    private array $skipped;

    private ChildListRecords $records;

    /**
     * @param \Closure(list<\MarkupCarve\Carve\Ast\Node>, \MarkupCarve\Carve\Ast\ChildSlot): list<\MarkupCarve\Carve\Ast\Node> $edit
     * @param list<\MarkupCarve\Carve\Ast\ChildSlot> $skip Slots the rewriter neither edits nor enters.
     */
    public function __construct(private \Closure $edit, array $skip = [])
    {
        $skipped = [];
        foreach ($skip as $slot) {
            $skipped[$slot->value] = true;
        }
        $this->skipped = $skipped;
        $this->records = new ChildListRecords($this);
    }

    public function document(\MarkupCarve\Carve\Ast\Generated\Document $document): \MarkupCarve\Carve\Ast\Generated\Document
    {
        return $this->rewriteDocument($document);
    }

    public function skips(ChildSlot $slot): bool
    {
        return isset($this->skipped[$slot->value]);
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node
     *
     * @param list<T> $items
     * @param class-string<T> $type
     *
     * @return list<T>
     */
    public function list(array $items, ChildSlot $slot, string $type): array
    {
        if (isset($this->skipped[$slot->value])) {
            return $items;
        }
        $edited = ($this->edit)(array_map($this->node(...), $items), $slot);
        $rewritten = array_map($this->rewrite(...), $edited);
        if ($rewritten === $items) {
            return $items;
        }

        return array_map(fn (Node $node) => $this->typed($node, $type), $rewritten);
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node
     *
     * @param list<T>|null $items
     * @param class-string<T> $type
     *
     * @return list<T>|null
     */
    public function optionalList(?array $items, ChildSlot $slot, string $type): ?array
    {
        return $items === null ? null : $this->list($items, $slot, $type);
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T|null $node
     * @param class-string<T> $type
     *
     * @return T|null
     */
    private function one(?Node $node, ChildSlot $slot, string $type): ?Node
    {
        if ($node === null || isset($this->skipped[$slot->value])) {
            return $node;
        }

        return $this->typed($this->rewrite($node), $type);
    }

    private function slots(?\MarkupCarve\Carve\Ast\Value\NodeSlots $slots, ChildSlot $slot): ?\MarkupCarve\Carve\Ast\Value\NodeSlots
    {
        if ($slots === null) {
            return null;
        }
        $items = [];
        foreach ($slots->items as $name => $nodes) {
            $items[$name] = $this->list($nodes, $slot, Node::class);
        }

        return $items === $slots->items ? $slots : new \MarkupCarve\Carve\Ast\Value\NodeSlots($items);
    }

    private function node(BlockContent|InlineContent|Node $item): Node
    {
        return $item instanceof Node ? $item : throw new \LogicException('A child list holds a value that is not a node');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @throws \InvalidArgumentException
     *
     * @return T
     */
    private function typed(Node $node, string $type): object
    {
        if (!$node instanceof $type) {
            throw new \InvalidArgumentException('A ' . $node->type()->value . ' node cannot stand in a ' . $type . ' slot');
        }

        return $node;
    }
@@METHODS@@
}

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
     * @param array<string, list<string>> $slotOrder Declared slot names per extension name; the walk visits slots in
     *   this order, then any undeclared ones in stored order.
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node): (bool|\MarkupCarve\Carve\Ast\Node))|null $enter Whether the
     *   rewriter enters a node the edit returned; a node it does not enter keeps its lists as they are. A returned node
     *   stands in for it, and the rewriter does not enter that one.
     */
    public function __construct(
        private \Closure $edit,
        private array $skip = [],
        private array $slotOrder = [],
        private ?\Closure $enter = null,
    ) {
        $skipped = [];
        foreach ($skip as $slot) {
            $skipped[$slot->value] = true;
        }
        $this->skipped = $skipped;
        $this->records = new ChildListRecords($this);
    }

    /**
     * Rewrites a document, visiting extension slots in the order its extension declarations give.
     */
    public function document(\MarkupCarve\Carve\Ast\Node\Document $document): \MarkupCarve\Carve\Ast\Node\Document
    {
        $order = [];
        foreach ($document->extensions ?? [] as $extension) {
            $order[$extension->name] = $extension->slots;
        }

        return $order === $this->slotOrder
            ? $this->rewriteDocument($document)
            : (new self($this->edit, $this->skip, $order, $this->enter))->rewriteDocument($document);
    }

    public function skips(ChildSlot $slot): bool
    {
        return isset($this->skipped[$slot->value]);
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node
     *
     * @param list<T> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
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
        $rewritten = array_map($this->descend(...), $edited);
        if ($rewritten === $items) {
            return $items;
        }

        return array_map(fn (Node $node) => $this->typed($node, $type), $rewritten);
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node
     *
     * @param list<T>|null $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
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
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     * @param class-string<T> $type
     *
     * @return T|null
     */
    private function one(?Node $node, ChildSlot $slot, string $type): ?Node
    {
        if ($node === null || isset($this->skipped[$slot->value])) {
            return $node;
        }

        return $this->typed($this->descend($node), $type);
    }

    private function descend(Node $node): Node
    {
        $enter = $this->enter === null ? true : ($this->enter)($node);
        if ($enter instanceof Node) {
            return $enter;
        }

        return $enter ? $this->rewrite($node) : $node;
    }

    private function slots(?\MarkupCarve\Carve\Ast\Value\NodeSlots $slots, ChildSlot $slot, string $extension): ?\MarkupCarve\Carve\Ast\Value\NodeSlots
    {
        if ($slots === null) {
            return null;
        }
        $items = $slots->items;
        foreach (array_unique([...$this->slotOrder[$extension] ?? [], ...array_keys($items)]) as $name) {
            if (isset($items[$name])) {
                $items[$name] = $this->list($items[$name], $slot, Node::class);
            }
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
     * @param \MarkupCarve\Carve\Ast\Node $node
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

final readonly class NodeSlots
{
    /** @var list<\MarkupCarve\Carve\Ast\NodeType> */
    private const BLOCK_TYPES = [
        @@BLOCK_TYPES@@
    ];

    /** @var list<\MarkupCarve\Carve\Ast\NodeType> */
    private const INLINE_TYPES = [
        @@INLINE_TYPES@@
    ];

    /** @var list<\MarkupCarve\Carve\Ast\NodeType> */
    private const TAB_BODY_TYPES = [
        @@TAB_BODY_TYPES@@
    ];

    /** @var list<\MarkupCarve\Carve\Ast\NodeType> */
    private const TAB_TITLE_TYPES = [
        @@TAB_TITLE_TYPES@@
    ];

    /**
     * @var array<string, list<\MarkupCarve\Carve\Ast\Node>>
     */
    public array $items;

    /**
     * @param array<string, array<int, \MarkupCarve\Carve\Ast\Node>> $items
     */
    public function __construct(array $items)
    {
        if ($items === []) {
            throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, '', 'Extension slots cannot be empty');
        }
        foreach ($items as $name => $nodes) {
            if (!preg_match('/^[a-z][a-z0-9_]*$/D', $name) || !array_is_list($nodes)) {
                throw new \MarkupCarve\Carve\Ast\CarveNodeError(self::class, (string) $name, 'Invalid extension slot');
            }
            ListValidator::elements(self::class, (string) $name, $nodes, \MarkupCarve\Carve\Ast\Node::class, self::BLOCK_TYPES);
        }
        $this->items = $items;
    }

    public function assertInline(): void
    {
        foreach ($this->items as $name => $nodes) {
            ListValidator::elements(self::class, (string) $name, $nodes, \MarkupCarve\Carve\Ast\Node::class, self::INLINE_TYPES, \MarkupCarve\Carve\Ast\Enum\SnippetMode::Block);
        }
    }

    public function assertBlock(): void
    {
        foreach ($this->items as $name => $nodes) {
            ListValidator::elements(self::class, (string) $name, $nodes, \MarkupCarve\Carve\Ast\Node::class, self::BLOCK_TYPES);
        }
    }

    public function assertTab(): void
    {
        foreach ($this->items as $name => $nodes) {
            if ($name === 'title') {
                ListValidator::elements(self::class, (string) $name, $nodes, \MarkupCarve\Carve\Ast\Node::class, self::TAB_TITLE_TYPES, \MarkupCarve\Carve\Ast\Enum\SnippetMode::Block);
            } else {
                ListValidator::elements(self::class, (string) $name, $nodes, \MarkupCarve\Carve\Ast\Node::class, self::TAB_BODY_TYPES, \MarkupCarve\Carve\Ast\Enum\SnippetMode::Inline);
            }
        }
    }
}

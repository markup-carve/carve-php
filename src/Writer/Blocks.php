<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * The block nodes as Carve source: the layout of C2-W-017 to C2-W-034 and the canonical forms of C2-W-035 to C2-W-060.
 * A block writes its lines behind `prefix`, the prefix of its containers.
 *
 * @internal
 */
final class Blocks
{
    use BlocksRules1;
    use BlocksRules2;
    use BlocksRules3;
    use BlocksRules4;
    use BlocksRules5;
    use BlocksRules6;

    /**
     * @var int
     */
    private const BLOCKS = 0;

    /**
     * @var int
     */
    private const TIGHT_ITEM = 1;

    /**
     * @var int
     */
    private const ENTRIES = 2;

    /**
     * A definition key or text of these characters reads back as written, so its line needs no read-back.
     *
     * @var string
     */
    private const PLAIN_KEY = '~^[A-Za-z0-9_-]+(?: [A-Za-z0-9_-]+)*$~';

    /**
     * @var string
     */
    private const PLAIN_TEXT = '~^[A-Za-z0-9 ._,:;!?-]*$~';

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const LAZY = [
        NodeType::ListNode, NodeType::ListItem, NodeType::BlockQuote, NodeType::DefinitionList,
        NodeType::DefinitionDescription, NodeType::Footnote,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const OPEN = [
        NodeType::ListNode, NodeType::ListItem, NodeType::DefinitionList, NodeType::DefinitionDescription,
        NodeType::Footnote,
    ];

    /**
     * C2-W-154: the containers whose last block decides how a column-0 line directly below them reads.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const LIST_LIKE = [
        NodeType::ListNode, NodeType::ListItem, NodeType::BlockQuote, NodeType::Footnote, NodeType::DefinitionList,
        NodeType::DefinitionDescription,
    ];

    private Inline $inline;

    /**
     * @var array<int, bool> First-line decisions by paragraph within this write.
     */
    private array $typedLeads = [];

    /**
     * @var \MarkupCarve\Carve\Ast\Node|null The block written above the current top-level block.
     */
    private ?Node $above = null;

    /**
     * @var \MarkupCarve\Carve\Ast\Node|null The block above the current sibling that its lines would still
     * belong to, past comment-only
     *   lines (C2-B-137).
     */
    private ?Node $reaching = null;

    /**
     * @var \MarkupCarve\Carve\Ast\Node|null The sibling written directly above the current top-level block.
     */
    private ?Node $belowSibling = null;

    /**
     * C2-W-155: the top-level blocks written one space in, by path; true where the attribute line stays at column 0.
     *
     * @var array<string, bool>
     */
    private array $indentPlan = [];

    /**
     * C2-W-155: the paragraphs that keep their indented first line below a list written one space in, by path.
     *
     * @var array<string, true>
     */
    private array $spelledLeads = [];

    /**
     * C2-W-080: inside a hard-break block or a line block a hard break is the bare line ending.
     */
    public bool $bareBreaks = false;

    private ?TableWriter $tables = null;

    private ?Lists $lists = null;

    private string $bodyOwner = 'body';

    private int $looseListItemDepth = 0;

    private int $unspellableListLeadDepth = 0;

    private int $blockDepth = 0;

    private int $untrackedDepth = 0;

    private int $fencedAncestors = 0;

    private int $fenceRun = 0;

    private int $figureGroupDepth = 0;

    /**
     * @var array<string, int>
     */
    private array $longestRunByPath = [];
}

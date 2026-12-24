<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * The inline nodes as Carve source (C2-W-069 to C2-W-080, C2-W-116). A line break of the content is a line feed in the
 * string; the block that holds the content places the lines.
 *
 * @internal
 */
final class Inline
{
    use InlineRules1;
    use InlineRules2;
    use InlineRules3;
    use InlineRules4;
    use InlineRules5;
    use InlineRules6;
    use InlineRules7;
    use InlineRules8;
    use InlineRules9;

    /**
     * C2-W-071, C2-W-116: the nodes that have only a braced form.
     *
     * @var array<string, string>
     */
    private const BRACED = Marks::BRACED_ONLY;

    /**
     * @var array<string, string>
     */
    private const PAIRED = Marks::BARE;

    /**
     * @var string The key of an emphasis or strong node array that holds the form `Writer\Check` decided for it, true
     *     for braced (carve-js `bracedPair`). No tree field starts with a NUL, so the key reaches no reader of the tree.
     */
    public const BRACED_FORM = "\0braced";

    /**
     * The nodes whose content stands between brackets, a barrier of the delimiter stack.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const BARRIERS = [
        NodeType::Link,
        NodeType::Image,
        NodeType::Span,
        NodeType::InlineFootnote,
        NodeType::InlineExtension,
        NodeType::CitationGroup,
    ];

    /**
     * How a text bracket pair reads (`pairForms()`): as text, as a construct, or as a construct only by the `[` or `{`
     * glued behind it.
     *
     * @var int
     */
    private const LITERAL_PAIR = 0;

    /**
     * @var int
     */
    private const FORMED_PAIR = 1;

    /**
     * @var int
     */
    private const FOLLOWED_PAIR = 2;

    /**
     * The characters a run of smart punctuation can continue with (data/smart-punctuation.json): `!+-.<=>()`.
     *
     * @var array<int, true>
     */
    private const SMART_RUN = Atom::RUN_CODES;

    /**
     * The first character of the written form of a node, where it does not depend on its fields.
     *
     * @var array<string, string>
     */
    private const FIRST = self::PAIRED + [
        'soft_break' => "\n",
        'link' => Atom::OPEN,
        'span' => Atom::OPEN,
        'footnote_ref' => Atom::OPEN,
        'image' => Atom::IMAGE,
        'literal_inline' => Atom::LITERAL,
        'inline_footnote' => Atom::CARET,
        'code' => Atom::TICK,
        'raw_inline' => Atom::TICK,
        'math' => Atom::MATH,
        'mention' => Atom::MENTION,
        'tag' => Atom::TAG,
        'caption_number' => '#',
        'symbol' => Atom::COLON,
        'inline_extension' => Atom::COLON,
        'autolink' => Atom::ANGLE,
        'xref' => Atom::XREF[0],
        'non_breaking_space' => ' ',
    ];

    /**
     * The node written before the one being written in its list past braced comments, null at the start of the list.
     */
    private ?Node $before = null;

    /**
     * The character written before the node being written past braced comments, -1 at the start of a line.
     */
    private int $visibleLast = -1;

    /**
     * Whether a braced comment stands directly before or behind the node being written in its list.
     */
    private bool $commentBefore = false;

    private bool $commentBehind = false;

    /**
     * The extension written last as its fallback, whose last visible node stands before the node behind it.
     */
    private ?Node $replaced = null;

    /**
     * `$visibleLast` and `$before` behind the last visible node at any depth, null where a fallback shows none so far.
     *
     * @var array{int, \MarkupCarve\Carve\Ast\Node|null}|null
     */
    private ?array $lastVisible = null;

    /**
     * The list of the last run of blank texts read, the offset behind the run and the offset before it.
     *
     * @var array{array<int, \MarkupCarve\Carve\Ast\Node>, int, int}|null
     */
    private ?array $blankRun = null;

    /**
     * The first character written behind the node being written past braced comments.
     */
    private int $visibleNext = -1;

    /**
     * Whether text, past braced comments, follows the node being written in its list (C2-I-105).
     */
    private bool $textNext = false;

    /**
     * The prefix and the value of the text node last written by `text`, for the run log of C2-W-146.
     */
    private int $textPrefix = 0;

    /**
     * @var string
     */
    private const ASCII_PUNCT = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    private int $leafDepth = 0;

    /**
     * The depth of inline footnotes around the node being written: no footnote forms inside one.
     */
    private int $noteDepth = 0;

    /**
     * @var array<string, true> C2-W-125 case eight: the paths of the links whose caret stays bare behind the escaped
     *   closers of a text note.
     */
    private array $caseEightLinks = [];

    /**
     * @var array<string, string|null> `collapsedShape()` by key and candidate. Kept across the writes of one outer
     *   write: each round writes every link again.
     */
    private array $collapsedReads = [];

    /**
     * The bytes of the keys and shapes `$collapsedReads` holds.
     */
    private int $collapsedBytes = 0;

    /**
     * The bytes `$collapsedReads` holds at most before it starts again.
     *
     * @var int
     */
    private const COLLAPSED_BYTES = 4194304;

    /**
     * Whether the span being written follows a bare `!`, behind which its bracket reads as span text (C2-W-125).
     */
    private bool $spanAfterBang = false;

    /**
     * C2-W-088: the characters of the leaf's text that the last write left bare.
     *
     * @var array<string, true>
     */
    private array $bareLeads = [];

    /**
     * The paths of nested content that logged repair kinds; see `content()`.
     *
     * @var array<string, true>
     */
    private array $kindPaths = [];

    /**
     * @var array<string, array{array<mixed>, bool}> The `onlyEmptyAt()` answer of each content, with the content.
     */
    private array $emptyContent = [];

    /**
     * Whether a kind or pair round writes the leaf again; its first write reported the losses of the content.
     */
    private bool $rewrite = false;

    private string $textValue = '';

    /**
     * The paths of the emphasis and strong nodes the last write of their leaf spelled braced; see `paired()`.
     *
     * @var array<string, true>
     */
    private array $bracedPaired = [];

    /**
     * C2-I-036: the atoms that are no host of an attribute block.
     *
     * @var array<string, true>
     */
    public const NO_HOSTS = [
        'mention' => true,
        'tag' => true,
        'xref' => true,
        'comment' => true,
        'raw_inline' => true,
        'smart_punctuation' => true,
        'soft_break' => true,
        'hard_break' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const VERBATIM = Position::TICK_NODES;
}

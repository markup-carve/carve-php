<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Generated\Tables;

/**
 * Where inline content is being written: the last character written, whether the next one starts a line of a block
 * that tests its lines for openers (C2-W-092), and the host it stands in.
 *
 * @internal
 */
final class Context
{
    public function atBlockCap(): bool
    {
        return $this->blockDepth + $this->untrackedDepth >= Tables::BLOCK_DEPTH;
    }

    /**
     * C2-B-190: the containers around the leaf where a list marker no longer fits below them, 0 where every opener does.
     */
    public function cappedDepth(): int
    {
        $depth = $this->blockDepth + $this->untrackedDepth;

        return $depth + 2 > Tables::BLOCK_DEPTH ? $depth : 0;
    }

    /**
     * Last code point written, -1 at the start of the content, 10 after a line break.
     */
    public int $last = -1;

    public bool $lineStart = false;

    /**
     * @var string|null The current line of the leaf as the line test read it, where it took a backslash as a block
     *   opener; and the same for the line before (C2-W-088).
     */
    public ?string $openedLine = null;

    public ?string $prevOpenedLine = null;

    /**
     * Open block containers around this text leaf.
     */
    public int $blockDepth = 0;

    /**
     * List and definition-list frames omitted by the writer's block recursion depth.
     */
    public int $untrackedDepth = 0;

    public bool $hasFencedAncestor = false;

    /**
     * The length of the colon run of the innermost fenced block around this text leaf, 0 outside one.
     */
    public int $fenceRun = 0;

    public bool $inQuote = false;

    /**
     * The continuation lines of this text start with a blank, so a marker-line plus never attaches them (C2-B-241).
     */
    public bool $indentedLines = false;

    /**
     * The rest of this source line when the next inline span crosses a line break.
     */
    public ?string $lineTail = null;

    /**
     * Source written after a multiline span, through the next line break or unknown inline node.
     */
    public string $lineAfterSpan = '';

    public int $lineAfterSpanPipeSource = -1;

    public int $lineAfterSpanPipeText = -1;

    /**
     * Whether the following text reaches the end of its source line without another inline node.
     */
    public bool $lineAfterSpanEnds = false;

    /**
     * Offset of the pipe in following text that must be escaped to keep the span's final line out of a table.
     */
    public int $escapeFollowingPipeAt = -1;

    /**
     * A line comment immediately precedes the current continuation line.
     */
    public bool $lineCommentBefore = false;

    /**
     * C2-W-092: what holds the paragraph: `top`, `quote`, `body` for an item or footnote, or `description` for a
     * description body. List markers interrupt every body line; description marks also interrupt description lines.
     */
    public string $owner = 'top';

    public bool $headingHost = false;

    /**
     * C2-B-090: the paragraph carries attributes, so an attribute line as its last line would stack on them.
     */
    public bool $attributed = false;

    /**
     * C2-W-121: the paragraph follows a description list, so a description mark at its start would join the list.
     */
    public bool $afterDescriptions = false;

    /**
     * C2-B-046: the content starts directly behind the marker of an item without a task.
     */
    public bool $boxLead = false;

    public bool $inCell = false;

    /**
     * C2-W-067: inside a form of a cell that no row crosses, where a hard break has no spelling.
     */
    public bool $heldBreaks = false;

    /**
     * C2-B-169: a cell of a row whose quoted titles pair a backtick across a cell pipe; each such backtick is escaped.
     */
    public bool $tickedTitles = false;

    /**
     * C2-B-169: which pipes of a verbatim value in a cell take a backslash.
     */
    public ValuePipes $valuePipes = ValuePipes::Bare;

    /**
     * Where the text being written starts in its text node: a fragment of a continued cell starts behind the wrap.
     */
    public int $fragmentFrom = 0;

    /**
     * C2-B-169: a bare run of the cell pairs with a run of a later cell, so each backtick that starts a run in its text
     * takes the backslash of the backtick kind.
     */
    public bool $cellKind = false;

    /**
     * C2-A-069: the content is one line of a line block, so every line ending in it ends the line.
     */
    public bool $inLineBlock = false;

    /**
     * The node being written is followed by a soft break.
     */
    public bool $beforeSoftBreak = false;

    public bool $beforeHardBreak = false;

    public bool $inBracket = false;

    /**
     * C2-W-099: tree hyphens that the text nodes directly before end with, and whether the next node is text that
     * starts with one, so a run split over text nodes is escaped as one run.
     */
    public int $hyphensBefore = 0;

    public bool $hyphenAfter = false;

    /**
     * The text node is the last of its content, so a hyphen written behind it is the closing mark of its parent.
     */
    public bool $lastInContent = false;

    /**
     * C2-I-114: the dots of the run a text node continues from the nodes before it, and goes on with in the nodes after.
     */
    public int $dotsBefore = 0;

    public int $dotsAfter = 0;

    /**
     * Whether this leaf has a backtick in a neighboring nonverbatim inline node.
     */
    public ?bool $neighborTick = null;

    /**
     * @var array<array{int, int, bool}>|null The backtick runs of this leaf in order: the offset in `$flat` of the
     *   text or node that holds each, its length, and whether it is text.
     */
    public ?array $tickRuns = null;

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Node>|null The inline nodes of the leaf whose text `$flat` holds, and their path.
     */
    public ?array $leafNodes = null;

    public string $leafPath = '';

    /**
     * @var array<string, array<int, true>>|false|null C2-W-088: the backticks of each text of the leaf that take a
     *   backslash, by path; false where the leaf has no such plan, null until first asked.
     */
    public array|false|null $tickPlan = null;

    /**
     * @var array<string, array<int, int>> The offset in the plan's flat leaf of each backtick of each text, by path.
     */
    public array $tickAt = [];

    /**
     * @var array<string, array<int, true>> The backticks inside a literal attribute block of each text that take a
     *   backslash where the writer escapes the block's brace, by text path.
     */
    public array $tickShielded = [];

    /**
     * @var array<int, true> The backticks of the plan's flat leaf that a line-start escape takes, by offset.
     */
    public array $tickForced = [];

    /**
     * C2-W-088: the backtick rounds escape the reported openers only, for a leaf whose kind rounds lose a node.
     */
    public bool $tickReportedOnly = false;

    /**
     * C2-W-080: a hard break is the bare line ending.
     */
    public bool $bareBreaks = false;

    /**
     * C2-A-068: a bare line ending reads as a hard break here, though the writer spells one as a backslash.
     */
    public bool $hardLines = false;

    /**
     * The list is written alone, as carve-js `writeInlines` writes a probe, so its end is no end of a line and its
     * last text keeps its spaces (C2-W-022 trims them only at the end of the content).
     */
    public bool $openEnd = false;

    /**
     * C2-B-236: a snippet value keeps the blanks before the CR at its end.
     */
    public bool $inSnippet = false;

    /**
     * Whether line starts of this content are tested for block openers at all.
     */
    public bool $blockLines = true;

    /**
     * @var array<string, int> C2-W-093: the `/` and `*` of the whole leaf, text and markup.
     */
    public array $counts = [];

    /**
     * @var array<string, int> The bare kinds open around the content: `emphasis`, `strong`.
     */
    public array $open = [];

    /**
     * The marks of the braced, emphasis and strong nodes open around the content since the last bracket (C2-I-055).
     */
    public string $marks = '';

    /**
     * The text of the leaf's own text nodes, each other node one `\0`, each break a line feed; null until the leaf
     * is first written. C2-W-094, C2-W-096: the bracket and brace tests read what follows a character in it.
     */
    public ?string $flat = null;

    /**
     * @var array<string, int> The offset in `$flat` of each text node of the leaf's own list, by path.
     */
    public array $flatAt = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType|null> The kind of the node that each `\0` of `$flat` stands for, by offset.
     */
    public array $flatTypes = [];

    /**
     * @var array<int, int> The first code point of the spelling of the node that each `\0` of `$flat` stands for.
     */
    public array $flatFirst = [];

    /**
     * @var array<int, string> The whole spelling of each `\0` that stands for an atom, by offset.
     */
    public array $flatAtoms = [];

    /**
     * @var array<int, bool> Whether the spelling of each `\0` may hold a closing brace, by offset.
     */
    public array $flatBraces = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Node> The node of each `\0` that is no atom, by offset.
     */
    public array $flatNodes = [];

    /**
     * @var array{0: array<int>, 1: array<int>, 2: array<string, int>, 3: array<string, int>, 4: array<string, int>, 5: string}|null
     *   The closer facts of the leaf for the brace test, found on first use.
     */
    public ?array $closers = null;

    /**
     * @var array<string, array<int, bool>>|null The marks that form a reader pair in the flat leaf; false where the read-back decides.
     */
    public ?array $partners = null;

    /**
     * @var array<string, array<int, bool>>|null The marks paired within the text currently being escaped inside a node.
     */
    public ?array $localPartners = null;

    /**
     * The content of a node being written, flattened as the leaf is, so its texts pair across their siblings.
     *
     * @var array{
     *     flat: string,
     *     at: array<string, int>,
     *     types: array<int, \MarkupCarve\Carve\Ast\NodeType|null>,
     *     nodes: array<int, \MarkupCarve\Carve\Ast\Node>,
     *     next: int,
     *     partners?: array<string, array<int, bool>>
     * }|null
     */
    public ?array $siblings = null;

    /**
     * @var array<string, array<int, true>>|null Brackets paired across the text of the current bracketed content.
     */
    public ?array $bracketPairs = null;

    /**
     * C2-I-118: whether the current bracketed content reaches the depth cap, where the read-back decides its marks.
     */
    public bool $pastCap = false;

    /**
     * Whether a `}` may stand in the written top-level leaf, found once per leaf (C2-I-064).
     */
    public ?bool $leafBraces = null;

    public string $textPath = '';

    /**
     * @var array<string, true> The texts a check writes for markup, by path: the parentheses of a lost ruby, which take
     * no backslash (C2-A-175).
     */
    public array $markTexts = [];

    /**
     * @var array<string, array{0: string, 1: bool, 2: bool, 3: bool, 4: int, 5: array<int, \MarkupCarve\Carve\Ast\Node>, 6: int}>
     *   The text children of
     * braced and paired spans, by path: the mark of the span, whether a sibling node stands behind and before the text,
     * whether the span is written braced whatever its escapes, the character behind its bare closer, the
     * children of the span and the index of the one behind the text. A slice for each text would grow with their square.
     */
    public array $spanTexts = [];

    public ?CommentClosers $commentClosers = null;

    /**
     * @var array{array<int, \MarkupCarve\Carve\Ast\Node>, string}|null The whole list of nodes that holds the one being
     *   written at its top level, and the path of that node; null outside of a node.
     */
    public ?array $leafContent = null;

    public ?State $writerState = null;

    /**
     * The offset in `$flat` of the text being escaped, -1 for a text inside another node.
     */
    public int $here = -1;

    /**
     * The next sibling can supply a smart run even inside a mark, where there is no flat offset.
     */
    public string $nextSmart = '';

    /**
     * The inline extension that is the next visible node behind the text being escaped, where that text ends in a colon.
     */
    public ?InlineExtension $extensionNext = null;

    /**
     * @var array<int, bool> Whether each character of the text being escaped took a backslash, so far.
     */
    public array $escapedAt = [];

    /**
     * C2-W-088: the offsets of the text being written where a block opener behind the marker of the line's block
     * starts; each takes its own escape and gives no kind.
     *
     * @var array<int, true>
     */
    public array $behindMarker = [];

    /**
     * C2-W-088: the offsets of the text being written whose escape no round of a bare parse reports but the
     * procedure still places (a block opener behind a marker, a text quote, a backtick a brace makes live).
     *
     * @var array<int, true>
     */
    public array $ownAt = [];

    /**
     * C2-W-146: whether the text being written starts a caret line that `unattached-caption` would report.
     */
    public bool $caretLine = false;

    public bool $inCaption = false;

    /**
     * C2-W-146: the offsets of the text being written that take a backslash because a pair rule of lint reports them.
     *
     * @var array<int, bool>
     */
    public array $pairEscapes = [];

    /**
     * C2-W-146: the offsets the pair rules ask for across the text nodes of a run, by the path of the text node.
     *
     * @var array<string, array<int, bool>>
     */
    public array $runPairEscapes = [];

    /**
     * C2-B-238: the offsets of the text being written that take a backslash so a leaf extension label closes where it ends.
     *
     * @var array<int, bool>
     */
    public array $labelEscapes = [];

    /**
     * C2-W-146: each text node and soft break of the content as written, in order, for the pair test of a run.
     *
     * @var array<\MarkupCarve\Carve\Writer\RunEntry>
     */
    public array $runLog = [];

    /**
     * @var array<int, bool>|null Whether each opening bracket of `$flat` takes a backslash, by offset.
     */
    public ?array $brackets = null;

    /**
     * @var array{string, array<int, bool>}|null The flat leaf, and whether a `]` may pair each of its `[` (C2-I-094).
     */
    public ?array $extensionCloses = null;

    /**
     * @var array<string, true> The keys of the document's link definitions (C2-W-094).
     */
    public array $labels = [];

    /**
     * C2-W-088: the opener kinds whose every potential opener in the leaf takes a backslash.
     *
     * @var array<string, true>
     */
    public array $kinds = [];

    /**
     * Whether the node written before the current text is text too, so a run of its characters goes on.
     */
    public bool $afterText = false;

    /**
     * C2-W-088: the kind of each repair escape of the text being written, by offset.
     *
     * @var array<int, string>
     */
    public array $escapeKinds = [];

    /**
     * Whether the brace just tested takes the backslash of C2-W-125 case one, which gives no kind (C2-W-088).
     */
    public bool $gluedBrace = false;

    /**
     * Whether that brace is glued before the opener of a node whose mark is not `#` (C2-I-060).
     */
    public bool $gluedNode = false;

    /**
     * C2-W-125, case one: the offsets of the text being written whose brace is glued before a node.
     *
     * @var array<int, true>
     */
    public array $gluedBraces = [];

    public function commentClosers(): CommentClosers
    {
        return $this->commentClosers ??= new CommentClosers();
    }
}

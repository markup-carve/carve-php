<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use Closure;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\ResolverBridge;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\Writer\HeapPages;
use stdClass;
use Throwable;

/**
 * @phpstan-type Holder array{string, string, \MarkupCarve\Carve\Lint\WalkedNode}
 * @phpstan-type RowSpan array{int, int, string}
 * @phpstan-type HolderKind array{type: string, inline: bool}
 * @phpstan-type Pathless array{array<int, mixed>, array<int, mixed>}
 *
 * @internal
 */
final class DataModel
{
    /**
     * @var array<string, true>
     */
    private const LEAVES = [
        'paragraph' => true,
        'caption' => true,
        'definition_term' => true,
        'heading' => true,
        'line' => true,
        'table_cell' => true,
        'table_row' => true,
        'code_block' => true,
        'raw_block' => true,
        'frontmatter' => true,
        'comment_block' => true,
    ];

    public static function isLineLeaf(string $type): bool
    {
        return isset(self::LEAVES[$type]);
    }

    /**
     * @var array<string, true>
     */
    private const BLOCK_OPAQUE = [
        'code_block' => true,
        'raw_block' => true,
        'frontmatter' => true,
        'link_reference_definition' => true,
        'abbreviation_def' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const VERBATIM = ['code_block' => true, 'raw_block' => true, 'frontmatter' => true, 'comment_block' => true];

    /**
     * Container types whose content starts at column zero.
     *
     * @var array<string, true>
     */
    private const ZERO_CONTENT = ['document' => true, 'block_quote' => true];

    /**
     * Container types whose content may require marker parsing.
     *
     * @var array<string, true>
     */
    private const MARKER_CONTENT = ['list_item' => true, 'footnote' => true, 'definition_description' => true];

    /**
     * @var array<string, true>
     */
    private const INLINE_HOLDERS = [
        'paragraph' => true,
        'caption' => true,
        'definition_term' => true,
        'heading' => true,
        'line' => true,
        'leaf_extension' => true,
        'cell_paragraph' => true,
        'code_block' => true,
        'raw_block' => true,
        'frontmatter' => true,
        'comment' => true,
        'include' => true,
        'snippet_definition' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const INLINE_LEAVES = [
        'paragraph' => true,
        'caption' => true,
        'definition_term' => true,
        'heading' => true,
        'line' => true,
        'cell_paragraph' => true,
        'leaf_extension' => true,
        'snippet_definition' => true,
    ];

    /**
     * @var array<string, string>
     */
    private const SHAPE_METHODS = [
        ':' => 'colonShape',
        '{' => 'braceShape',
        '#' => 'headingShape',
        '=' => 'headingShape',
        '>' => 'quoteShape',
        '%' => 'commentShape',
        '^' => 'captionShape',
        '|' => 'rowShape',
        '`' => 'codeShape',
        '[' => 'bracketShape',
    ];

    public const INLINE_PARENTS = Node::INLINE_PARENTS;

    /**
     * @var list<string>
     */
    private const ROW_GROUPS = ['table_head', 'table_body', 'table_foot'];

    /**
     * @var list<\stdClass>
     */
    public array $lines = [];

    /**
     * @var list<\stdClass>
     */
    public array $blocks = [];

    /**
     * @var list<\stdClass> One record per distinct id of the tree, in order of first occurrence (C2-W-150).
     */
    public array $ids = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Lint\WalkedNode> Blocks the walk passes on, by path, in walk order.
     */
    private array $blockWalked = [];

    /**
     * @var array<string, array{type: string, inline: bool}>
     */
    private array $holderByPath = [];

    /**
     * @var array<int, array<string, \stdClass>> By quote depth, then path.
     */
    private array $containerCache = [];

    /**
     * @var array<string, int>
     */
    private array $quoteDepths = ['' => 0];

    private int $maskCursor = 0;

    /**
     * @var array<string, int> The comments the walk passed in each row group.
     */
    private array $rowGroupComments = [];

    /**
     * @var array<string, int> C2-W-149: the position among the rows of its group of each row behind a comment of the group.
     */
    private array $rowIndexes = [];

    /**
     * @param \MarkupCarve\Carve\Lint\Context $context
     * @param \Closure(\stdClass): void $onInline
     * @param \Closure(\stdClass): bool $onBlock Whether the rules keep the record past the call.
     * @param \Closure(string, string, string, \MarkupCarve\Carve\Ast\Node, int, int, int): bool $acceptBlock
     * @param \Closure(string, string): bool $mightUseBlock
     * @param \Closure(string, \MarkupCarve\Carve\Ast\Node|null, int, int): bool $mightUseInline
     * @param bool $textRuns
     * @param string $textRunNeedles Necessary characters of every active text-run rule; empty disables the lexical gate.
     * @param bool $plainTableCellGate Whether all active table-cell rules have the known lexical preconditions.
     */
    public function __construct(
        private Context $context,
        private Closure $onInline,
        private Closure $onBlock,
        private Closure $acceptBlock,
        private Closure $mightUseBlock,
        private Closure $mightUseInline,
        private bool $textRuns,
        private string $textRunNeedles,
        private bool $plainTableCellGate,
    ) {
        $this->build();
    }

    public static function imageLine(AstNode $node): bool
    {
        $children = Support::kids($node);

        return count($children) === 1 && $children[0] instanceof Image;
    }

    private function quoteDepth(string $path): int
    {
        if (isset($this->quoteDepths[$path])) {
            return $this->quoteDepths[$path];
        }
        $parent = $this->context->layout->parent($path);

        return $this->quoteDepths[$path] = $this->quoteDepth($parent)
            + (($this->context->nodeTypes[$parent] ?? '') === 'block_quote' ? 1 : 0);
    }

    private static function quoteStart(Line $line, int $marks = PHP_INT_MAX): int
    {
        $text = $line->text;
        $at = strspn($text, " \t");
        $length = strlen($text);
        while ($marks-- > 0 && ($text[$at] ?? '') === '>' && (($text[$at + 1] ?? '') === ' ' || $at + 1 === $length)) {
            $at++;
            if (($text[$at] ?? '') === ' ') {
                $at++;
            }
            $at += strspn($text, " \t", $at);
        }

        return $line->start + $at;
    }

    /**
     * The end of up to `$quotes` quote marks, each with its leading and one following space or tab.
     */
    private static function quotePrefixEnd(string $text, int $quotes): int
    {
        $at = 0;
        for ($mark = 0; $mark < $quotes; $mark++) {
            $at += strspn($text, " \t", $at);
            if (($text[$at] ?? '') !== '>') {
                break;
            }
            $at++;
            if (($text[$at] ?? '') === ' ' || ($text[$at] ?? '') === "\t") {
                $at++;
            }
        }

        return $at;
    }

    private static function trimEnd(string $text): string
    {
        return rtrim($text, " \t");
    }

    private static function punctuation(int $code): bool
    {
        return ($code >= 33 && $code <= 47) || ($code >= 58 && $code <= 64)
            || ($code >= 91 && $code <= 96) || ($code >= 123 && $code <= 126);
    }

    private function masked(Line $line): string
    {
        if ($line->opaque) {
            return $line->text;
        }
        $text = $line->text;
        $length = strlen($text);
        $masks = $this->context->leafMask;
        while (isset($masks[$this->maskCursor]) && $masks[$this->maskCursor][1] <= $line->start) {
            $this->maskCursor++;
        }
        for ($j = $this->maskCursor; isset($masks[$j]) && $masks[$j][0] < $line->end; $j++) {
            [$from, $to, $path, $type] = $masks[$j];
            $a = max(0, $from - $line->start);
            $b = min($length, $to - $line->start);
            // C2-B-027: the quote marks that prefix a later line of an inline span in a quote are no characters of the span.
            if ($from < $line->start && !isset(self::BLOCK_OPAQUE[$type])) {
                $quotes = $this->quoteDepth($path);
                if ($quotes > 0) {
                    $a = max($a, min($b, self::quotePrefixEnd($line->text, $quotes)));
                }
            }
            if ($a < $b) {
                $text = substr_replace($text, str_repeat("\0", $b - $a), $a, $b - $a);
            }
        }
        // ASCII punctuation behind an odd run of backslashes is escaped; a backslash is punctuation itself.
        $raw = $line->text;
        for ($at = strpos($raw, '\\'); $at !== false; $at = strpos($raw, '\\', $at + $run)) {
            $run = strspn($raw, '\\', $at);
            for ($k = 1; $k < $run; $k += 2) {
                $text[$at + $k] = "\0";
            }
            if ($run % 2 === 1 && $at + $run < $length && self::punctuation(ord($raw[$at + $run]))) {
                $text[$at + $run] = "\0";
            }
        }

        return $text;
    }

    // This assembles the line, block, and inline projections in a single source walk.

    private function build(): void
    {
        [$rows, $pipeTables, $fragments, $seenIds] = $this->buildWalk();
        $c = $this->context;
        // The line records reuse memory freed by the walk. Large allocator caches can otherwise force a new 2 MB page.
        HeapPages::release();
        $holders = $this->lineHolders();
        $needBounds = $this->buildLineRecords($holders);
        if ($c->needsInlineAttributeFacts) {
            (new InlineSourceFacts($c))->populate($this->lines);
        }
        if ($c->writerRangesOnly) {
            return;
        }
        // The colon runs read no neighbor, and links would leave cycles that no rule run clears.
        if (!$c->colonRunsOnly) {
            $this->linkLineRecords($holders);
            $this->markTableLines($rows, $pipeTables);
        }
        $this->buildNodes($needBounds);
        if ($needBounds) {
            $this->markColonContainers();
        }
        if ($fragments) {
            $this->renderedIds($seenIds);
        }
        // Only the line ownership above reads the spans; the rules keep the records they look up themselves.
        $this->blocks = [];
    }

    /**
     * @phpstan-return array<int, Holder|null>
     */
    private function lineHolders(): array
    {
        $c = $this->context;
        $count = count($c->lines);
        if ($count > 1 && $c->lines[$count - 1]->text === '' && str_ends_with($c->source, "\n")) {
            $count--;
        }
        $holders = array_fill(0, $count, null);
        foreach ($this->blockWalked as $path => $item) {
            $path = (string)$path;
            $nodeType = $c->nodeTypes[$path] ?? '';
            // A block comment is the leaf comment_block.
            if (!isset(self::LEAVES[$nodeType]) && $nodeType !== 'comment') {
                continue;
            }
            $type = $item->type;
            if ($item->startLine === 0 && $item->node instanceof TableRow) {
                $this->holdJoinedRow($item, $holders);
            }
            if ($item->startLine === 0 || !isset(self::LEAVES[$type])) {
                continue;
            }
            for ($n = $item->startLine; $n <= min($item->endLine, $count); $n++) {
                $holders[$n - 1] = [$item->path, $type, $item];
            }
        }

        return $holders;
    }

    /**
     * C2-W-157: a row a continuation joined holds each of its lines, but no comment line between them (C2-B-175).
     *
     * @param \MarkupCarve\Carve\Lint\WalkedNode $item
     * @param array<int, array{string, string, \MarkupCarve\Carve\Lint\WalkedNode}|null> $holders
     */
    private function holdJoinedRow(WalkedNode $item, array &$holders): void
    {
        $span = $this->joinedRowSpan($item->path);
        if ($span === null) {
            return;
        }
        [$start, $end, $first, $last] = $span;
        // The first line starts behind its container prefixes, as `markContent` says for a row with a position.
        $line = $this->context->lines[$first - 1] ?? null;
        if ($line !== null) {
            $line->content = $start;
        }
        $row = new WalkedNode($item->node, $item->path, $item->parent, $item->index, $item->type, $start, $end, $first, $last);
        for ($n = $first; $n <= $last && array_key_exists($n - 1, $holders); $n++) {
            if (preg_match('/^[ \t>]*%%/', $this->context->lines[$n - 1]->text) !== 1) {
                $holders[$n - 1] = [$item->path, $item->type, $row];
            }
        }
    }

    /**
     * A row a continuation joined has no `pos` (C2-A-158); its layout entry gives the span.
     *
     * @return array{int, int, int, int}|null The start and end byte, and the first and last line.
     */
    private function joinedRowSpan(string $path): ?array
    {
        $entry = $this->context->layoutEntries[$path] ?? null;
        $start = $entry['startOffset'] ?? null;
        $end = $entry['endOffset'] ?? null;

        return is_int($start) && is_int($end)
            ? [$start, $end, $this->context->lineOf($start), $this->context->lineOf(max($start, $end - 1))] : null;
    }

    /**
     * @phpstan-param array<int, Holder|null> $holders
     */
    private function buildLineRecords(array $holders): bool
    {
        $c = $this->context;
        $needBounds = str_contains($c->source, ':::');
        $count = count($holders);
        for ($i = 0; $i < $count; $i++) {
            $sourceLine = $c->lines[$i];
            $held = $holders[$i];
            [$path, $leaf, $holder] = $held ?? ['', 'none', null];
            $linePath = $sourceLine->path !== '' ? $sourceLine->path : $path;
            $marks = isset(self::VERBATIM[$leaf]) ? $this->quoteDepth($path) : PHP_INT_MAX;
            $start = $sourceLine->content !== null
                && $sourceLine->content >= $sourceLine->start
                && $sourceLine->content <= $sourceLine->end
                ? $sourceLine->content
                : self::quoteStart($sourceLine, $marks);
            $masked = $sourceLine->masked = $this->masked($sourceLine);
            $body = self::trimEnd(substr($masked, $start - $sourceLine->start));
            $rawBody = $masked === $sourceLine->text
                ? $body : self::trimEnd(substr($sourceLine->text, $start - $sourceLine->start));
            $quoteAt = strpos($sourceLine->text, '>');
            $record = new LineRecord(
                number: $i + 1,
                start: $sourceLine->start,
                end: $sourceLine->end,
                text: $masked,
                body: $body,
                body_start: $start,
                body_end: $start + strlen($body),
                blank: $leaf === 'none' && $body === '',
                leaf: $leaf,
                leaf_id: $path,
                leaf_first: $holder !== null && $holder->startLine === $i + 1,
                leaf_start: $holder !== null ? $holder->start : -1,
                leaf_head: null,
                leaf_next: null,
                table_above: null,
                table_below: null,
                table_path: null,
                row_path: null,
                attached_here: isset($c->attachedLines[$i + 1]),
                closes_container: false,
                ancestor_path: $linePath,
                quote_depth: $this->quoteDepth($path),
                quote_marks: null,
                quote_prefix: $quoteAt !== false && $quoteAt < $start - $sourceLine->start,
                raw_body: $rawBody,
                lazy: null,
                open_colon: [],
                own_closer: false,
                shape: self::shape($body),
                path: $linePath,
            );
            $needBounds = $needBounds || $record->path === '';
            $this->lines[] = $record;
        }

        return $needBounds;
    }

    /**
     * @phpstan-param array<int, Holder|null> $holders
     */
    private function linkLineRecords(array $holders): void
    {
        foreach ($this->lines as $i => $record) {
            $record->prev = $this->lines[$i - 1] ?? null;
            $record->prev2 = $this->lines[$i - 2] ?? null;
            $record->next = $this->lines[$i + 1] ?? null;
            $record->next2 = $this->lines[$i + 2] ?? null;
            $held = $holders[$i];
            if ($held !== null) {
                $record->leaf_head = $this->lines[$held[2]->startLine - 1] ?? null;
                $record->leaf_next = $this->lines[$held[2]->endLine] ?? null;
            } else {
                $record->leaf_next = $record->next;
            }
        }
    }

    /**
     * @phpstan-param list<RowSpan> $pipeTables
     * @phpstan-param list<RowSpan> $rows
     */
    private function markTableLines(array $rows, array $pipeTables): void
    {
        // A table row's lines name the row, as carve-js marks them (C2-W-138).
        foreach ($rows as [$first, $last, $rowPath]) {
            for ($i = $first; $i <= $last && isset($this->lines[$i]); $i++) {
                $this->lines[$i]->row_path = $rowPath;
            }
        }
        foreach ($pipeTables as [$first, $last, $tablePath]) {
            $seen = null;
            for ($i = $first; $i <= $last && isset($this->lines[$i]); $i++) {
                $line = $this->lines[$i];
                $line->table_above = $seen;
                $line->table_path ??= $tablePath;
                if (!str_starts_with($line->raw_body, '%%')) {
                    $seen = $line;
                }
            }
            $seen = null;
            for ($i = min($last, count($this->lines) - 1); $i >= $first; $i--) {
                $line = $this->lines[$i];
                $line->table_below = $seen;
                if (!str_starts_with($line->raw_body, '%%')) {
                    $seen = $line;
                }
            }
        }
    }

    /**
     * @phpstan-return array{list<RowSpan>, list<RowSpan>, bool, array<string, int>}
     */
    private function buildWalk(): array
    {
        $c = $this->context;
        $runs = [];
        $openRuns = [];
        $pendingRuns = [];
        $seenIds = [];
        /** @var array<string, true> $numberedPanels */
        $numberedPanels = [];
        $fragments = false;
        $pipeTables = [];
        $rows = [];
        $holderOf = [];
        $title = null;
        // The lint visit registered every node in walk order; the index counts the earlier children of the same parent.
        $childCounts = [];
        foreach ($c->layout->nodes() as $path => $node) {
            $path = (string)$path;
            $parent = $c->layout->parent($path);
            $item = $this->walked($path, $node, $parent, $path === '' ? 0 : ($childCounts[$parent] = ($childCounts[$parent] ?? -1) + 1));
            $parentHolder = $this->holderByPath[$item->parent] ?? null;
            $titled = false;
            if ($title !== null || self::field($item->node, 'title') !== null) {
                $this->walkTitle($item, $title, $parentHolder, $titled);
            }
            $type = $item->type;
            if ($type === 'table' || $type === 'table_row' || $type === 'comment') {
                $this->walkRows($item, $rows, $pipeTables);
            }
            if (
                !$c->writerRangesOnly && !$c->colonRunsOnly
                && ($type === 'heading' || $type === 'link' || $type === 'figure_group' || self::field($item->node, 'attrs') !== null)
            ) {
                $this->walkIds($item, $seenIds, $numberedPanels, $fragments);
            }
            if ($this->textRuns) {
                if ($type === 'text' || $type === 'soft_break') {
                    $this->walkTextRuns($item, $parentHolder, $titled, $runs, $openRuns, $pendingRuns);
                } else {
                    unset($openRuns[$item->parent], $pendingRuns[$item->parent]);
                }
            }
            if ($parentHolder === null || $parentHolder['inline'] || $type === 'caption' || Support::kids($item->node) !== []) {
                $this->walkInline($item, $parentHolder, $holderOf);
            }
        }
        (new TextRunEmitter($this->context))->emit($runs, $this->mightUseInline, $this->onInline);
        unset($runs, $openRuns, $childCounts, $item, $node);
        $this->holderByPath = [];

        return [$rows, $pipeTables, $fragments, $seenIds];
    }

    /**
     * @phpstan-param HolderKind|null $parentHolder
     * @phpstan-param array{path: string, holder: HolderKind}|null $title
     */
    private function walkTitle(WalkedNode $item, ?array &$title, ?array &$parentHolder, bool &$titled): void
    {
        $type = $item->type;
        // C2-B-120: the title of a block is inline content of one line; the walk visits it before the other slots.
        if ($title !== null && str_starts_with($item->path, $title['path'] . '/')) {
            $titled = strlen($item->parent) + 6 === strlen($title['path']);
            if ($titled) {
                $parentHolder = $title['holder'];
            }
        } else {
            $title = is_array(self::field($item->node, 'title'))
                ? ['path' => $item->path . '/title', 'holder' => ['type' => $type, 'inline' => true]] : null;
        }
    }

    /**
     * @phpstan-param list<RowSpan> $pipeTables
     * @phpstan-param list<RowSpan> $rows
     */
    private function walkRows(WalkedNode $item, array &$rows, array &$pipeTables): void
    {
        $c = $this->context;
        $type = $item->type;
        if ($type === 'comment') {
            if (in_array($c->nodeTypes[$item->parent] ?? '', self::ROW_GROUPS, true)) {
                $this->rowGroupComments[$item->parent] = ($this->rowGroupComments[$item->parent] ?? 0) + 1;
            }
        } elseif ($type === 'table_row') {
            if (isset($this->rowGroupComments[$item->parent])) {
                $this->rowIndexes[$item->path] = $item->index - $this->rowGroupComments[$item->parent];
            }
            if ($item->startLine > 0) {
                $rows[] = [$item->startLine - 1, $item->endLine - 1, $item->path];
            } else {
                $span = $this->joinedRowSpan($item->path);
                if ($span !== null) {
                    $rows[] = [$span[2] - 1, $span[3] - 1, $item->path];
                }
            }
        } elseif ($type === 'table' && $c->layout->sourceFormat($item->path) === 'pipe' && $item->startLine > 0) {
            $pipeTables[] = [$item->startLine - 1, $item->endLine - 1, $item->path];
        }
    }

    /**
     * @phpstan-param array<string, true> $numberedPanels
     * @phpstan-param array<string, int> $seenIds
     */
    private function walkIds(WalkedNode $item, array &$seenIds, array &$numberedPanels, bool &$fragments): void
    {
        $type = $item->type;
        // An authored id, then the id generated for a heading.
        $attrs = self::field($item->node, 'attrs');
        $authored = $attrs instanceof Attributes ? $attrs->id : null;
        $generated = $item->node instanceof Heading ? $item->node->generatedId : null;
        if (is_string($authored) || is_string($generated)) {
            $xref = $type === 'heading' || self::numberedCaption($item->node) || isset($numberedPanels[$item->path]);
            foreach ([$authored, $generated] as $id) {
                if (!is_string($id)) {
                    continue;
                }
                if (isset($seenIds[$id])) {
                    // One record per id; a later occurrence in the HTML still makes it rendered.
                    $record = $this->ids[$seenIds[$id]];
                    $record->rendered = $record->rendered || $type !== 'frontmatter';
                    $record->xref = $record->xref || $xref;

                    continue;
                }
                $seenIds[$id] = count($this->ids);
                $record = (object)[
                    'type' => 'id',
                    'id' => $id,
                    'owner' => $type,
                    'index' => count($this->ids),
                    'start' => $item->start,
                    // C2-A-218: a metadata key renders no element.
                    'rendered' => $type !== 'frontmatter',
                    'xref' => $xref,
                ];
                if ($type === 'heading') {
                    $record->heading_text = self::plain(Support::kids($item->node));
                }
                $this->ids[] = $record;
            }
        }
        $this->trackFragmentOrPanels($item, $numberedPanels, $fragments);
    }

    /**
     * @phpstan-param array<string, true> $numberedPanels
     */
    private function trackFragmentOrPanels(WalkedNode $item, array &$numberedPanels, bool &$fragments): void
    {
        $type = $item->type;
        if ($item->node instanceof Link && str_starts_with($item->node->href ?? '', '#')) {
            $fragments = true;
        } elseif ($type === 'figure_group' && self::numberedCaption($item->node)) {
            foreach (self::panelPaths($item->node, $item->path) as $panel) {
                $numberedPanels[$panel] = true;
            }
        }
    }

    /**
     * @phpstan-param array<string, int> $openRuns
     * @phpstan-param HolderKind|null $parentHolder
     * @phpstan-param array<string, \MarkupCarve\Carve\Lint\TextRunRecord> $pendingRuns
     * @phpstan-param list<\MarkupCarve\Carve\Lint\TextRunRecord> $runs
     */
    private function walkTextRuns(
        WalkedNode $item,
        ?array $parentHolder,
        bool $titled,
        array &$runs,
        array &$openRuns,
        array &$pendingRuns,
    ): void {
        $c = $this->context;
        $parentType = $c->nodeTypes[$item->parent] ?? 'document';
        if ($titled || isset(self::INLINE_PARENTS[$parentType])) {
            // Shared fallback nodes leave gaps between their original siblings.
            $extension = $parentType === NodeType::InlineExtension->value;
            $key = $extension ? dirname($item->path) : $item->parent;
            $index = $extension ? (int)basename($item->path) : $item->index;
            $open = $openRuns[$key] ?? null;
            $pending = $pendingRuns[$key] ?? null;
            if ($item->startLine > 0) {
                if ($open !== null && $runs[$open]->precedes($index, $item, $extension)) {
                    $runs[$open]->end = $item->end;
                    $runs[$open]->next = $index + 1;
                } else {
                    $candidate = new TextRunRecord(
                        'text_run',
                        $item->parent,
                        $parentType,
                        $parentHolder['type'] ?? $parentType,
                        $pending !== null && $pending->precedes($index, $item, $extension) ? $pending->start : $item->start,
                        $item->end,
                        $index + 1,
                    );
                    if (
                        $this->textRunNeedles !== ''
                        && strcspn(
                            $c->source,
                            $this->textRunNeedles . '}',
                            $candidate->start,
                            $candidate->end - $candidate->start,
                        )
                        === $candidate->end - $candidate->start
                    ) {
                        $pendingRuns[$key] = $candidate;
                    } else {
                        $runs[] = $candidate;
                        $openRuns[$key] = array_key_last($runs);
                        unset($pendingRuns[$key]);
                    }
                }
            } else {
                ($open !== null ? $runs[$open] : $pending)?->passOver($index, $item, $extension);
                array_push($runs, ...$this->joinedRuns($item, $parentType, $parentHolder['type'] ?? $parentType));
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Lint\TextRunRecord>
     */
    private function joinedRuns(WalkedNode $item, string $parentType, string $leaf): array
    {
        $runs = [];
        $pieces = $item->node instanceof Text ? $this->context->joinedText?->of($item->node) : null;
        foreach ($pieces ?? [] as [$start, $end]) {
            $runs[] = new TextRunRecord('text_run', $item->parent, $parentType, $leaf, $start, $end, $item->index + 1);
        }

        return $runs;
    }

    /**
     * @phpstan-param array<string, HolderKind> $holderOf
     * @phpstan-param HolderKind|null $parentHolder
     */
    private function walkInline(WalkedNode $item, ?array $parentHolder, array &$holderOf): void
    {
        $c = $this->context;
        $type = $item->type;
        // The caption of an image paragraph is a block (C2-W-140).
        if ($type === 'caption') {
            $parentHolder = null;
        }
        if ($parentHolder !== null && $parentHolder['inline']) {
            if (
                $item->startLine > 0 && $item->path !== ''
                && ($this->mightUseInline)($type, $item->node, $item->start, $item->end)
            ) {
                $inline = new InlineRecord(
                    $type,
                    $item->path,
                    $c->nodeTypes[$item->parent] ?? 'document',
                    $parentHolder['type'],
                    $item->start,
                    $item->end,
                    substr($c->source, $item->start, $item->end - $item->start),
                );
                if ($item->node instanceof Strong && str_contains($inline->text, '/')) {
                    $inline->glob_slash = (new InlineSourceFacts($c))->globSlash($item->node);
                }
                $inline->has_attrs = self::field($item->node, 'attrs') !== null;
                if (isset($c->dataNodeTypes[$type]) || isset($c->dataNodeTypes['*'])) {
                    // The rules that read `node` build it from `nodeSource` on first read (DataRules::field).
                    $inline->nodeSource = $item->node;
                }
                ($this->onInline)($inline);
            }
        } elseif ($parentHolder === null) {
            $this->blockWalked[$item->path] = $item;
        }
        if (Support::kids($item->node) !== [] || ($item->node instanceof InlineExtension && $item->node->slots !== null)) {
            if (isset(self::INLINE_HOLDERS[$type])) {
                // One shared array per holder type; there is one entry per path below a holder.
                $holderOf[$type] ??= ['type' => $type, 'inline' => isset(self::INLINE_LEAVES[$type])];
                $this->holderByPath[$item->path] = $holderOf[$type];
            } elseif ($parentHolder !== null) {
                $this->holderByPath[$item->path] = $parentHolder;
            }
        }
    }

    /**
     * C2-W-150: the ids only the rendered HTML carries, footnote and note marks and raw HTML anchors. Only a fragment
     * link reads them, so only a document with one pays for the render.
     *
     * @param array<string, int|true> $seen The ids with a record.
     *
     * @return void
     */
    private function renderedIds(array $seen): void
    {
        try {
            $html = Carve::render($this->context->renderable ?? $this->context->source, $this->renderOptions());
        } catch (Throwable) {
            return;
        }
        preg_match_all('/<[a-zA-Z][^>]*?\sid="([^"]*)"|<a\b[^>]*?\sname="([^"]*)"/', $html, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $id = html_entity_decode(($match[2] ?? '') !== '' ? $match[2] : ($match[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $this->ids[] = (object)[
                'type' => 'id',
                'id' => $id,
                'owner' => 'html',
                'index' => count($this->ids),
                'start' => 0,
                'rendered' => true,
                'xref' => false,
            ];
        }
    }

    /**
     * The render options of the lint run: its includes and heading ids.
     */
    private function renderOptions(): TypedOptions
    {
        $includes = $this->context->options['includes'] ?? null;
        $headingIds = $this->context->options['headingIds'] ?? null;

        return new TypedOptions(
            headingIds: is_string($headingIds) ? HeadingIds::tryFrom($headingIds) ?? HeadingIds::KeepCase : HeadingIds::KeepCase,
            includes: is_array($includes) || $includes instanceof Closure ? (new ResolverBridge())->typedIncludes($includes) : null,
        );
    }

    /**
     * C2-B-207: the paths of the panels of a figure group, as the resolver finds them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $group
     * @param string $path
     *
     * @return array<string>
     */
    public static function panelPaths(AstNode $group, string $path): array
    {
        $paths = [];
        foreach (Support::kids($group) as $k => $child) {
            $captioned = ($child instanceof Paragraph || $child instanceof CodeBlock || $child instanceof BlockQuote
                || $child instanceof Math) && self::field($child, 'caption') !== null;
            if ($child instanceof Table || $captioned) {
                $paths[] = $path . '/children/' . $k;
            }
        }

        return $paths;
    }

    /**
     * C2-B-207: a table, figure, figure group or panel whose caption holds a number mark.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    public static function numberedCaption(AstNode $node): bool
    {
        $caption = self::field($node, 'caption');
        $stack = $caption instanceof AstNode ? [$caption] : [];
        while ($stack !== []) {
            $next = array_pop($stack);
            if ($next instanceof CaptionNumber) {
                return true;
            }
            array_push($stack, ...Support::kids($next));
        }

        return false;
    }

    private static function ruby(Ruby $node): string
    {
        $out = '';
        foreach ($node->pairs as $pair) {
            $out .= self::plain($pair->base) . '(' . self::plain($pair->annotation) . ')';
        }

        return $out;
    }

    /**
     * A field of a node by its schema name, null when the node type has no such field.
     */
    public static function field(AstNode $node, string $name): mixed
    {
        return $node->{$name} ?? null;
    }

    /**
     * C2-H-143: the plain text of inline nodes.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return string
     */
    public static function plain(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if ($node instanceof AstNode) {
                $out .= self::plainOf($node);
            }
        }

        return $out;
    }

    private static function plainOf(AstNode $node): string
    {
        return self::plainLeaf($node) ?? match (true) {
            $node instanceof Ruby => self::ruby($node),
            $node instanceof InlineExtension => $node->name === 'index' ? '' : self::plain($node->children),
            $node instanceof Symbol, $node instanceof FootnoteRef, $node instanceof InlineFootnote, $node instanceof Xref,
            $node instanceof RawInline, $node instanceof Comment, $node instanceof CriticComment,
            $node instanceof CitationGroup => '',
            default => self::plain(Support::kids($node)),
        };
    }

    /**
     * The plain text of a leaf that carries its text in a field, or null for any other node.
     */
    private static function plainLeaf(AstNode $node): ?string
    {
        return match (true) {
            $node instanceof Text, $node instanceof Code, $node instanceof LiteralInline, $node instanceof Math => $node->value,
            $node instanceof SoftBreak, $node instanceof HardBreak => ' ',
            $node instanceof NonBreakingSpace => "\u{00A0}",
            $node instanceof Image => $node->alt ?? '',
            $node instanceof Mention => '@' . $node->target,
            $node instanceof Tag => '#' . $node->name,
            $node instanceof SmartPunctuation => $node->glyph,
            $node instanceof Autolink => $node->text ?? $node->href,
            $node instanceof CaptionNumber => $node->n === null ? '' : (string)$node->n,
            $node instanceof Abbreviation => $node->key,
            default => null,
        };
    }

    /**
     * The line shape of `line-shapes.json` that a body has, read without the requires and at conditions (the `shape`
     * line field of `lint-model.json`); `text` when no other shape fits.
     *
     * @param string $body
     *
     * @return string
     */
    private static function shape(string $body): string
    {
        if ($body === '') {
            return 'blank';
        }
        $method = self::SHAPE_METHODS[$body[0]] ?? null;
        if ($method !== null) {
            return self::{$method}($body);
        }
        if (str_starts_with($body, '---') || str_starts_with($body, '***') || str_starts_with($body, '___')) {
            return 'thematic_break';
        }
        if (preg_match('/^[-*] /', $body)) {
            return 'bullet';
        }
        if (preg_match('/^[0-9A-Za-z][^.)]*[.)] /', $body)) {
            return 'ordered';
        }

        return 'text';
    }

    private static function headingShape(string $body): string
    {
        return preg_match('/^[#=]{1,6} +\S/', $body) ? 'heading' : 'text';
    }

    private static function quoteShape(string $body): string
    {
        return preg_match('/^>(?: |$)/', $body) ? 'quote' : 'text';
    }

    private static function commentShape(string $body): string
    {
        return str_starts_with($body, '%%%') ? 'comment_block_opener' : (str_starts_with($body, '%%') ? 'comment_only' : 'text');
    }

    private static function captionShape(string $body): string
    {
        return str_starts_with($body, '^ ') ? 'caption' : 'text';
    }

    private static function rowShape(string $body): string
    {
        return str_ends_with($body, '|') ? 'table_row' : 'text';
    }

    private static function codeShape(string $body): string
    {
        return str_starts_with($body, '```') ? 'code_fence_opener' : 'text';
    }

    private static function colonShape(string $body): string
    {
        if (preg_match('/^:{3,}[ \t]*$/', $body)) {
            return 'div_bare_run';
        }
        if (str_starts_with($body, ':::')) {
            return 'div_opener';
        }
        if (preg_match('/^::(?: |$)/', $body)) {
            return 'term';
        }

        return preg_match('/^:[^:]/', $body) ? 'description' : 'text';
    }

    private static function braceShape(string $body): string
    {
        if (str_starts_with($body, '{{') && str_ends_with($body, '}}')) {
            return 'include';
        }

        // C2-B-090: glued valid blocks and trailing whitespace, read with the attribute grammar.
        return LineShapes::attributeLine($body, 0, strlen($body), new Attrs()) ? 'attribute_line' : 'text';
    }

    private static function bracketShape(string $body): string
    {
        if (str_contains($body, ']:')) {
            return str_starts_with($body, '[^') ? 'footnote_definition' : 'link_definition';
        }

        return 'text';
    }

    /**
     * @return list<string>
     */
    public static function ancestors(Context $context, string $path): array
    {
        $types = [];
        while ($path !== '') {
            $path = $context->layout->parent($path);
            if (isset($context->nodeTypes[$path])) {
                $types[] = $context->nodeTypes[$path];
            }
        }

        return $types;
    }

    public static function quoteMarks(string $text): int
    {
        $at = 0;
        $marks = 0;
        while (true) {
            $at += strspn($text, " \t", $at);
            if (($text[$at] ?? '') !== '>' || !in_array($text[$at + 1] ?? '', ['', ' ', "\t"], true)) {
                return $marks;
            }
            $marks++;
            $at++;
        }
    }

    public static function lazy(Context $context, stdClass $line): bool
    {
        if (
            $line->leaf_first || !in_array(
                $line->leaf,
                ['paragraph', 'caption', 'definition_term', 'heading', 'line', 'table_cell'],
                true,
            )
        ) {
            return false;
        }
        $line->quote_marks ??= self::quoteMarks($line->text);
        if ($line->quote_marks < $line->quote_depth) {
            return true;
        }
        $path = $line->leaf_id;
        while (is_string($path) && $path !== '') {
            $path = $context->layout->parent($path);
            $content = $context->layout->contentColumn($path);
            if ($content !== null) {
                return $context->layout->columnOf($line->body_start, $line->quote_marks) < $content;
            }
        }

        return false;
    }

    // Container metadata combines marker, content, and quote positions.

    private function container(string $path, int $quotes): stdClass
    {
        if (isset($this->containerCache[$quotes][$path])) {
            return $this->containerCache[$quotes][$path];
        }
        $type = $this->context->nodeTypes[$path] ?? 'document';
        $isQuoteOrDocument = isset(self::ZERO_CONTENT[$type]);
        $layoutContent = $isQuoteOrDocument ? null : $this->context->layout->contentColumn($path);
        $content = $isQuoteOrDocument ? 0
            : ($layoutContent
                ?? $this->context->layout->columnOf($this->context->layout->startOffset($path) ?? 0, $quotes));
        if ($layoutContent === null && isset(self::MARKER_CONTENT[$type])) {
            $from = $this->openerStart($this->context->layout->startOffset($path) ?? 0, $quotes);
            $lineEnd = strpos($this->context->source, "\n", $from);
            $written = substr($this->context->source, $from, ($lineEnd === false ? strlen($this->context->source) : $lineEnd) - $from);
            $marker = match ($type) {
                'list_item' => '/^(?:[-*]|[0-9]+[.)]|[A-Za-z][.)])[ \t]+/',
                'footnote' => '/^\[\^[^\]]+\]:[ \t]+/',
                default => '/^:[ \t]+/',
            };
            if (preg_match($marker, $written, $match)) {
                $content = max($content, $this->context->layout->columnOf($from + strlen($match[0]), $quotes));
            }
        }

        return $this->containerCache[$quotes][$path] = (object)[
            'type' => $type,
            'content_column' => $content,
            'marker_column' => $this->context->layout->markerColumn($path),
            'start_line' => $this->startLine($path, $quotes),
        ];
    }

    // The line of the opener itself: attribute lines above it do not start the block (carve-php#5344).

    private function startLine(string $path, int $quotes): int
    {
        $start = $this->context->layout->startOffset($path);

        return $start === null ? 1 : $this->context->lineOf($this->openerStart($start, $quotes));
    }

    private function openerStart(int $start, int $quotes): int
    {
        $s = $this->context->source;
        $at = $start;
        $sawAttribute = false;
        while (($s[$at] ?? '') === '{' || ($sawAttribute && substr($s, $at, 2) === '%%')) {
            $sawAttribute = true;
            $end = strpos($s, "\n", $at);
            if ($end === false) {
                return $start;
            }
            $at = $end + 1;
            $at += strspn($s, " \t", $at);
            for ($left = $quotes; $left > 0 && ($s[$at] ?? '') === '>'; $left--) {
                $at++;
                $at += strspn($s, " \t", $at);
            }
        }

        return $at;
    }

    // Node records retain the shape-specific fields required by the shared data grammar.

    /**
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $parent
     * @param int $index
     *
     * @return \MarkupCarve\Carve\Lint\WalkedNode
     */
    private function walked(string $path, AstNode $node, string $parent, int $index): WalkedNode
    {
        $type = $node instanceof Comment && $node->form === CommentForm::Block ? 'comment_block' : $this->context->nodeTypes[$path];
        if ($node instanceof FigureGroup || $node instanceof BlockExtension) {
            $node = (new PanelView())->of($node);
        }
        $pos = Support::pos($node);

        return $pos === null
            ? new WalkedNode($node, $path, $parent, $index, $type)
            : new WalkedNode(
                $node,
                $path,
                $parent,
                $index,
                $type,
                $pos->startOffset,
                $pos->endOffset,
                $pos->startLine,
                $pos->endLine,
            );
    }

    private function buildNodes(bool $needBounds): void
    {
        $c = $this->context;
        // Without colon containers only fillPathsOnly() reads the spans, and a block there only names a line
        // without a path that starts at or before the block's end, with its text at or after the block's start.
        $pathless = $needBounds && !str_contains($c->source, ':::') ? $this->pathlessLines() : null;
        foreach ($this->blockWalked as $path => $item) {
            $path = (string)$path;
            if ($path === '') {
                continue;
            }
            $spanData = $this->blockStart($item, $needBounds);
            if ($spanData === null) {
                continue;
            }
            [$node, $span, $start, $end, $line] = $spanData;
            $type = $item->type;
            $parentType = $c->nodeTypes[$item->parent] ?? 'document';
            if (
                !(($this->mightUseBlock)($type, $parentType))
                && !in_array($type, ['div', 'directive', 'admonition', 'figure_group', 'line_block'], true)
            ) {
                // All blocks still contribute their source spans to line ownership, even when no rule can read a record.
                if ($needBounds && ($pathless === null || self::coversPathless($pathless, $start, $end))) {
                    $this->blocks[] = new BlockBounds($type, $item->path, $start, $end, $start);
                }

                continue;
            }
            [$quotes, $ownerPath, $itemPath] = $this->blockOwners($item);
            [$bounds, $opener, $openerText, $lastLine] = $this->blockBounds($item, $node, $span, $start, $end, $line, $quotes);
            $itemOwnerType = $c->nodeTypes[$itemPath] ?? 'document';
            if (!(($this->acceptBlock)($type, $parentType, $itemOwnerType, $node, $start, $end, $item->index))) {
                if ($needBounds && ($pathless === null || self::coversPathless($pathless, $start, $end))) {
                    $this->blocks[] = new BlockBounds(...$bounds);
                }

                continue;
            }
            $record = $this->blockRecord(
                $item,
                $node,
                $span,
                $start,
                $end,
                $line,
                $lastLine,
                $opener,
                $openerText,
                $quotes,
                $ownerPath,
                $itemPath,
            );
            // A record the rules keep carries the same span fields, so it is its own bounds entry.
            $kept = ($this->onBlock)($record);
            if ($needBounds && ($pathless === null || self::coversPathless($pathless, $start, $end))) {
                $this->blocks[] = $kept ? $record : new BlockBounds(...$bounds);
            }
        }
        $this->blockWalked = [];
    }

    /**
     * @phpstan-return array{\MarkupCarve\Carve\Ast\Node, array{int, int}|null, int, int, \stdClass}|null
     */
    private function blockStart(WalkedNode $item, bool $needBounds): ?array
    {
        $c = $this->context;
        $node = $item->node;
        $hasPos = $item->startLine > 0;
        if (
            $this->plainTableCellGate && !$needBounds && $node instanceof TableCell && $node->span === null
            && $hasPos && $item->end >= $item->start
            && strcspn($c->source, '<>~?{^', $item->start, $item->end - $item->start) === $item->end - $item->start
        ) {
            return null;
        }
        // C2-W-140: every block has a record; a row a continuation joined has no `pos` (C2-A-158), so its layout gives the span.
        $entry = $hasPos ? null : ($c->layoutEntries[$item->path] ?? null);
        /** @var array{0: int, 1: int}|null $span */
        $span = is_int($entry['startOffset'] ?? null) && is_int($entry['endOffset'] ?? null)
            ? [$entry['startOffset'], $entry['endOffset']] : null;
        if (!$hasPos && $span === null) {
            return null;
        }
        [$start, $end] = $hasPos ? [$item->start, $item->end] : $span;
        // The encoder counts lines from the same offsets, so a node's own start line is the line of its start.
        $included = $span !== null || Support::pos($node)?->file !== null;
        $line = $this->lines[($included ? $c->lineOf($start) : $item->startLine) - 1] ?? null;
        if ($line === null) {
            return null;
        }

        return [$node, $span, $start, $end, $line];
    }

    /**
     * @phpstan-return array{int, string, string}
     */
    private function blockOwners(WalkedNode $item): array
    {
        $c = $this->context;
        $quotes = $this->quoteDepth($item->path);
        $ownerPath = $item->parent;
        while (($c->nodeTypes[$ownerPath] ?? '') === 'definition_list' && $ownerPath !== '') {
            $ownerPath = $c->layout->parent($ownerPath);
        }
        $itemPath = $ownerPath;
        while (in_array($c->nodeTypes[$itemPath] ?? '', ['admonition', 'directive', 'div', 'figure_group'], true) && $itemPath !== '') {
            $itemPath = $c->layout->parent($itemPath);
        }
        if (($c->nodeTypes[$itemPath] ?? '') !== 'list_item') {
            $itemPath = '';
        }

        return [$quotes, $ownerPath, $itemPath];
    }

    /**
     * @phpstan-param \MarkupCarve\Carve\Ast\Node $node
     * @phpstan-param array<mixed>|null $span
     *
     * @phpstan-return array{array<string, mixed>, int, string|null, \stdClass|null}
     */
    private function blockBounds(WalkedNode $item, AstNode $node, ?array $span, int $start, int $end, stdClass $line, int $quotes): array
    {
        $c = $this->context;
        $type = $item->type;
        $openerText = null;
        $lastLine = null;
        $checkOpener = $type === NodeType::Div->value || self::field($node, 'attrs') !== null;
        $opener = $checkOpener ? $this->openerStart($start, $quotes) : $start;
        $bounds = [
            'type' => $type,
            'path' => $item->path,
            'start' => $start,
            'end' => $end,
            'opener_start' => $opener,
        ];
        if (in_array($type, ['div', 'directive', 'admonition', 'figure_group', 'line_block'], true)) {
            $openerText = $c->layout->openerText($opener);
            $lastLine = $this->lines[($span === null ? $item->endLine : $c->lineOf(max($start, $end - 1))) - 1] ?? $line;
            $bounds['opener_text'] = $openerText;
            $bounds['line'] = $line;
            $bounds['last_line'] = $lastLine;
        }

        return [$bounds, $opener, $openerText, $lastLine];
    }

    /**
     * @phpstan-param \MarkupCarve\Carve\Ast\Node $node
     * @phpstan-param array<mixed>|null $span
     */
    private function blockRecord(
        WalkedNode $item,
        AstNode $node,
        ?array $span,
        int $start,
        int $end,
        stdClass $line,
        ?stdClass $lastLine,
        int $opener,
        ?string $openerText,
        int $quotes,
        string $ownerPath,
        string $itemPath,
    ): BlockRecord {
        $c = $this->context;
        $type = $item->type;
        if ($lastLine === null) {
            $lastLine = $this->lines[($span === null ? $item->endLine : $c->lineOf(max($start, $end - 1))) - 1] ?? $line;
        }
        $owner = $this->container($ownerPath, $quotes);
        $itemOwner = $itemPath === $ownerPath ? $owner : $this->container($itemPath, $quotes);
        $parent = $item->parent === $ownerPath ? $owner
            : ($item->parent === $itemPath ? $itemOwner : $this->container($item->parent, $quotes));
        $record = new BlockRecord(
            type: $type,
            path: $item->path,
            identity: $item->path,
            start: $start,
            end: $end,
            text: null,
            line: $line,
            last_line: $lastLine,
            column: null,
            opener_column: null,
            mark_column: null,
            quote_depth_internal: $quotes,
            opener_start: $opener,
            opener_text: $openerText,
            owner: $owner,
            item_owner: $itemOwner,
            parent: $parent,
            index: $item->index,
            attributed: self::field($node, 'attrs') !== null,
            image_line: $type === 'paragraph' && self::imageLine($node),
            after_quote_mark: null,
            prev_type: null,
        );
        $this->decorateBlockRecord($record, $item, $node);

        return $record;
    }

    /**
     * @phpstan-param \MarkupCarve\Carve\Ast\Node $node
     */
    private function decorateBlockRecord(BlockRecord $record, WalkedNode $item, AstNode $node): void
    {
        $c = $this->context;
        $type = $item->type;
        if (in_array($type, ['table', 'table_row', 'table_cell'], true)) {
            $tablePath = $item->path;
            while ($tablePath !== '' && ($c->nodeTypes[$tablePath] ?? '') !== 'table') {
                $tablePath = $c->layout->parent($tablePath);
            }
            $record->source_format = $tablePath !== '' ? $c->layout->sourceFormat($tablePath) : null;
        }
        if ($type === 'table_row' || $type === 'table_cell') {
            $rowPath = $type === 'table_row' ? $item->path : $c->layout->parent($item->path);
            $groupType = $c->nodeTypes[$c->layout->parent($rowPath)] ?? null;
            $record->group = in_array($groupType, self::ROW_GROUPS, true) ? $groupType : null;
            $record->row_index = $this->rowIndexes[$rowPath] ?? (int)substr($rowPath, strrpos($rowPath, '/') + 1);
        }
        if (isset($c->dataNodeTypes[$type]) || isset($c->dataNodeTypes['*'])) {
            $record->node = null;
            $record->nodeSource = $node;
        }
    }

    /**
     * The text starts of the lines, and for each line the start of the first line from there on that has no path.
     *
     * @return array{0: array<int, mixed>, 1: array<int, mixed>}
     */
    private function pathlessLines(): array
    {
        $bodyStarts = [];
        foreach ($this->lines as $line) {
            $bodyStarts[] = $line->body_start;
        }
        $next = array_fill(0, count($this->lines), PHP_INT_MAX);
        $following = PHP_INT_MAX;
        for ($i = count($this->lines) - 1; $i >= 0; $i--) {
            if ($this->lines[$i]->path === '') {
                $following = $this->lines[$i]->start;
            }
            $next[$i] = $following;
        }

        return [$bodyStarts, $next];
    }

    /**
     * @param array{0: array<int, mixed>, 1: array<int, mixed>} $pathless
     * @param int $start
     * @param int $end
     */
    private static function coversPathless(array $pathless, int $start, int $end): bool
    {
        [$bodyStarts, $next] = $pathless;
        $low = 0;
        $high = count($bodyStarts);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($bodyStarts[$mid] < $start) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return ($next[$low] ?? PHP_INT_MAX) <= $end;
    }

    /**
     * @param int $at
     * @param list<\stdClass> $bounds
     * @param int $next
     * @param array<int, \stdClass> $open
     */
    private static function boundaryAt(int $at, array $bounds, int &$next, array &$open): string
    {
        while (isset($bounds[$next]) && $bounds[$next]->start <= $at) {
            $open[] = $bounds[$next++];
        }
        $found = '';
        foreach ($open as $i => $block) {
            if ($block->end <= $at) {
                unset($open[$i]);
            } elseif (strlen($block->path) > strlen($found)) {
                $found = $block->path;
            }
        }

        return $found;
    }

    /**
     * @param list<\stdClass> $blocks
     * @param bool $pathTie
     * @param string $field
     */
    private static function orderBlocks(array &$blocks, string $field = 'start', bool $pathTie = true): void
    {
        $previous = null;
        foreach ($blocks as $block) {
            if (
                $previous !== null
                && ($previous->$field > $block->$field
                    || ($pathTie && $previous->$field === $block->$field
                        && strlen($previous->path) > strlen($block->path)))
            ) {
                usort($blocks, static fn (stdClass $a, stdClass $b): int => ($a->$field <=> $b->$field)
                    ?: ($pathTie ? strlen($a->path) <=> strlen($b->path) : 0));

                return;
            }
            $previous = $block;
        }
    }

    private function fillPathsOnly(): void
    {
        $previous = null;
        foreach ($this->blocks as $block) {
            if (
                $previous !== null
                && ($previous->start > $block->start
                    || ($previous->start === $block->start && strlen($previous->path) > strlen($block->path)))
            ) {
                usort($this->blocks, static fn (stdClass $a, stdClass $b): int => ($a->start <=> $b->start)
                    ?: (strlen($a->path) <=> strlen($b->path)));

                break;
            }
            $previous = $block;
        }
        $next = 0;
        $open = [];
        foreach ($this->lines as $line) {
            while (isset($this->blocks[$next]) && $this->blocks[$next]->start <= $line->body_start) {
                $open[] = $this->blocks[$next++];
            }
            foreach ($open as $i => $block) {
                if ($block->end < $line->start) {
                    unset($open[$i]);
                } elseif ($line->path === '' && strlen($block->path) > strlen($line->path)) {
                    $line->path = $block->path;
                }
            }
        }
    }

    /**
     * A colon container is closed by a bare run of at least its width on a later line of its own
     * that no block inside it covers: a run that closed a child is the child's closer.
     *
     * @param list<\stdClass> $colon
     * @param list<\stdClass> $blocks Source-ordered block bounds.
     *
     * @return array<string, true> The paths of the closed containers.
     */
    private function closedColons(array $colon, array $blocks): array
    {
        $byPath = [];
        foreach ($colon as $entry) {
            $byPath[$entry->path] = $entry;
        }
        if ($byPath === []) {
            return [];
        }
        $runs = [];
        foreach ($this->context->lines as $sourceLine) {
            if (!str_contains($sourceLine->text, ':')) {
                continue;
            }
            $from = self::quoteStart($sourceLine);
            $text = rtrim(substr($sourceLine->text, $from - $sourceLine->start));
            if (strlen($text) >= 3 && strspn($text, ':') === strlen($text)) {
                $runs[] = [$from, $from + strlen($text), $sourceLine->number];
            }
        }
        $closed = [];
        if ($runs === []) {
            return $closed;
        }
        $next = 0;
        $stack = [];
        foreach ($runs as [$start, $end, $number]) {
            while (isset($blocks[$next]) && $blocks[$next]->start <= $start) {
                $block = $blocks[$next++];
                while ($stack !== [] && $stack[array_key_last($stack)]->end < $block->start) {
                    array_pop($stack);
                }
                $stack[] = $block;
            }
            while ($stack !== [] && $stack[array_key_last($stack)]->end < $end) {
                array_pop($stack);
            }
            $entry = $stack === [] ? null : ($byPath[$stack[array_key_last($stack)]->path] ?? null);
            if (
                $entry !== null && $number > $entry->first_line && $number <= $entry->last_line
                && $end - $start >= $entry->width
            ) {
                $closed[$entry->path] = true;
            }
        }

        return $closed;
    }

    /**
     * The bare colon runs outside verbatim text, by line index.
     *
     * @return array<int, array{open_colon: array<\stdClass>, closes_container: bool, own_closer: bool}>
     */
    public function bareColonRuns(): array
    {
        $runs = [];
        foreach ($this->lines as $i => $line) {
            /** @var object{shape: string|null, leaf: string, open_colon: array<\stdClass>, closes_container: bool, own_closer: bool} $line */
            if ($line->shape === 'div_bare_run' && !isset(self::VERBATIM[$line->leaf])) {
                $runs[$i] = [
                    'open_colon' => $line->open_colon,
                    'closes_container' => $line->closes_container,
                    'own_closer' => $line->own_closer,
                ];
            }
        }

        return $runs;
    }

    // Track nested colon runs and container boundaries in source order.

    private function markColonContainers(): void
    {
        if (!str_contains($this->context->source, ':::')) {
            $this->fillPathsOnly();

            return;
        }
        $pathBlocks = $this->blocks;
        self::orderBlocks($pathBlocks);
        $bounds = array_values(array_filter($pathBlocks, static fn (stdClass $block): bool => in_array(
            $block->type,
            ['block_quote', 'list_item', 'footnote', 'definition_description'],
            true,
        )));
        $source = $this->context->sourceColonRuns;
        $colon = $source === null ? $this->colonEntries($pathBlocks, $bounds) : [];
        $closed = $this->closedColons($colon, $pathBlocks);
        foreach ($colon as $entry) {
            $entry->closed = isset($closed[$entry->path]);
        }
        usort($colon, static fn (stdClass $a, stdClass $b): int => $a->start <=> $b->start);
        $this->markColonLines($pathBlocks, $bounds, $colon);
        $this->markOwnClosers($colon);
        foreach ($source ?? [] as $i => $run) {
            $this->lines[$i]->open_colon = $run['open_colon'];
            $this->lines[$i]->closes_container = $run['closes_container'];
            $this->lines[$i]->own_closer = $run['own_closer'];
        }
    }

    /**
     * @phpstan-param list<\stdClass> $bounds
     * @phpstan-param list<\stdClass> $pathBlocks
     *
     * @phpstan-return list<\stdClass>
     */
    private function colonEntries(array $pathBlocks, array $bounds): array
    {
        $nextBound = 0;
        $openBounds = [];
        $colon = [];
        $colonBlocks = array_values(array_filter($pathBlocks, static fn (stdClass $block): bool => in_array(
            $block->type,
            ['div', 'directive', 'admonition', 'figure_group', 'line_block'],
            true,
        )));
        self::orderBlocks($colonBlocks, 'opener_start', false);
        foreach ($colonBlocks as $block) {
            if (
                preg_match('/^(:{3,})/', $block->opener_text, $match) !== 1
            ) {
                continue;
            }
            $start = $block->opener_start;
            $kind = match ($block->type) {
                'admonition' => 'admonition', 'figure_group' => 'figure group', 'line_block' => 'line block',
                default => preg_match('/^:{3,}[ \t]+\\\\(?:[ \t]|$)/', $block->opener_text) ? 'hard-break block' : 'div',
            };
            $colon[] = (object)[
                'width' => strlen($match[1]),
                'line' => $this->context->lineOf($start),
                'column' => $start - ($this->lines[$this->context->lineOf($start) - 1]->start ?? 0) + 1,
                'kind' => $kind,
                'start' => $start,
                'end' => $block->end,
                'owner' => self::boundaryAt($start, $bounds, $nextBound, $openBounds),
                'last_line' => $block->last_line->number,
                'first_line' => $block->line->number,
                'path' => $block->path,
                'own_closed' => false,
            ];
        }

        return $colon;
    }

    /**
     * @phpstan-param list<\stdClass> $bounds
     * @phpstan-param list<\stdClass> $colon
     * @phpstan-param list<\stdClass> $pathBlocks
     */
    private function markColonLines(array $pathBlocks, array $bounds, array $colon): void
    {
        $nextBound = 0;
        $openBounds = [];
        $nextColon = 0;
        $openColon = [];
        $nextPath = 0;
        $openPaths = [];
        foreach ($this->lines as $line) {
            while (isset($pathBlocks[$nextPath]) && $pathBlocks[$nextPath]->start <= $line->body_start) {
                $openPaths[] = $pathBlocks[$nextPath++];
            }
            while ($openPaths !== [] && $openPaths[array_key_last($openPaths)]->end < $line->start) {
                array_pop($openPaths);
            }
            if ($line->path === '') {
                $line->path = $openPaths === [] ? '' : $openPaths[array_key_last($openPaths)]->path;
            }
            // Only a bare colon run reads open-colon metadata or can close a container.
            if ($line->shape !== 'div_bare_run') {
                continue;
            }
            $this->markBareColonLine($line, $bounds, $nextBound, $openBounds, $colon, $nextColon, $openColon);
        }
    }

    /**
     * @phpstan-param list<\stdClass> $bounds
     * @phpstan-param list<\stdClass> $colon
     * @phpstan-param array<int, \stdClass> $openBounds
     * @phpstan-param array<int, \stdClass> $openColon
     */
    private function markBareColonLine(
        stdClass $line,
        array $bounds,
        int &$nextBound,
        array &$openBounds,
        array $colon,
        int &$nextColon,
        array &$openColon,
    ): void {
        $boundary = self::boundaryAt($line->body_start, $bounds, $nextBound, $openBounds);
        while (isset($colon[$nextColon]) && $colon[$nextColon]->start < $line->body_start) {
            $openColon[] = $colon[$nextColon++];
        }
        foreach ($openColon as $i => $entry) {
            if ($entry->closed && $line->number > $entry->last_line) {
                unset($openColon[$i]);

                continue;
            }
            $gap = $entry->end < $line->start - 1
                ? substr($this->context->source, $entry->end, $line->start - $entry->end) : '';
            if ($entry->end < $line->start - 1 && trim($gap, " \t\r\n>") !== '') {
                unset($openColon[$i]);

                continue;
            }
            if (
                $entry->start < $line->body_start
                && ($entry->end >= $line->start - 1 || (!$entry->closed && trim($gap, " \t\r\n>") === ''))
                && $entry->owner === $boundary
            ) {
                $line->open_colon[] = $entry;
            }
        }
        usort($line->open_colon, static fn (stdClass $a, stdClass $b): int => $b->start <=> $a->start);
        foreach ($line->open_colon as $entry) {
            if ($entry->width <= strlen($line->body)) {
                $line->closes_container = true;
                $entry->own_closed = true;

                break;
            }
        }
    }

    /**
     * @phpstan-param list<\stdClass> $colon
     */
    private function markOwnClosers(array $colon): void
    {
        // carve#6974: the anonymous div a bare run opens has a closer of its own when a later run closed it first.
        $divs = [];
        foreach ($colon as $entry) {
            if ($entry->kind === 'div') {
                $divs[$entry->start] = $entry;
            }
        }
        foreach ($this->lines as $line) {
            if ($line->shape === 'div_bare_run' && isset($divs[$line->body_start])) {
                $line->own_closer = $divs[$line->body_start]->own_closed;
            }
        }
    }
}

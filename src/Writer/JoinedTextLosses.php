<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-A-040, C2-W-117: adjacent texts read back as one text, so a loss in it belongs to each supplied text whose
 * characters changed. A line comment takes the rest of its line, texts included (C2-I-023, C2-I-024).
 *
 * @internal
 */
final class JoinedTextLosses
{
    /**
     * @var string
     */
    private const BLANK = " \t";

    /**
     * The changed fields by node path, with the kind of the node.
     *
     * @var array<string, string>
     */
    private array $changed = [];

    /**
     * The paths of the texts that a comment took.
     *
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * The nodes that a comment took, with their kinds.
     *
     * @var array<string, string>
     */
    private array $gone = [];

    /**
     * Whether the last comment of the line holds the backslash of a hard break (C2-I-024).
     */
    private bool $takesBreak = false;

    /**
     * The line comment that the supplied nodes at the cursor are in.
     */
    private ?OpenComment $open = null;

    /**
     * The position in its run and the start of the first text that can have the next lost range.
     *
     * @var array{int, int}
     */
    private array $cursor = [0, 0];

    private bool $inCell = false;

    /**
     * The number of open forms that no row of a cell crosses.
     */
    private int $held = 0;

    /**
     * Whether the node at the cursor stands behind a comment whose backslash pairs with that of a hard break.
     */
    private bool $glued = false;

    private bool $keepsLead = false;

    /**
     * The loss paths and their ancestors, true for a lost node.
     *
     * @var array<string, bool>
     */
    private array $lost = [];

    private readonly VanishedBlocks $vanished;

    private readonly InlineLineEnds $ends;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param bool $isSettled Whether no pass writes the source again. Then only what a line comment takes is reported, also
     *   behind a braced comment, where a report would change what such a pass writes. The blanks at the end of a line,
     *   which the tree still holds, are no loss (C2-W-151).
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly WriteResult $written,
        private readonly bool $isSettled = false,
    ) {
        $this->vanished = new VanishedBlocks($read);
        foreach ($written->diagnostics as $entry) {
            $at = (string)$entry->path;
            $this->lost[$at] = ($this->lost[$at] ?? false) || $entry->code->value === 'structure-unspellable';
            while ($at !== '') {
                $at = substr($at, 0, (int)strrpos($at, '/'));
                if (isset($this->lost[$at])) {
                    break;
                }
                $this->lost[$at] = false;
            }
        }
        $this->ends = new InlineLineEnds($read, $this->lost);
    }

    /**
     * The losses with those of the texts that `$readback` holds changed.
     */
    public function with(Node $tree, Node $readback): WriteResult
    {
        $this->changed = [];
        $this->gone = [];
        $this->block($tree, $readback, '');

        return $this->changed === [] && $this->gone === [] ? $this->written
            : new WriteResult($this->written->source, $this->merged($this->written->diagnostics));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function merged(array $diagnostics): array
    {
        $known = [];
        foreach ($diagnostics as $at => $entry) {
            $path = (string)$entry->path;
            // A text a comment took is a changed value, not a lost node. A lost node has no loss of its value.
            if (
                $entry->code->value === 'structure-unspellable' ? isset($this->taken[$path])
                    : str_ends_with($path, '/value') && isset($this->gone[substr($path, 0, -strlen('/value'))])
            ) {
                unset($diagnostics[$at]);
            } else {
                $known[$entry->code->value === 'structure-unspellable' ? $path . '/value' : $path] = true;
            }
        }
        foreach ($this->gone as $path => $kind) {
            if (!($this->lost[$path] ?? false)) {
                $diagnostics[] = new Diagnostic(
                    new RecordCode('structure-unspellable'),
                    Severity::Warning,
                    Channel::RenderLoss,
                    "Carve source cannot spell a $kind node here",
                    $path,
                );
            }
        }
        foreach ($this->changed as $path => $kind) {
            if (!isset($known[$path . '/value'])) {
                $diagnostics[] = new Diagnostic(
                    new RecordCode('field-unspellable'),
                    Severity::Warning,
                    Channel::RenderLoss,
                    "Carve source cannot spell the value field of a $kind node here",
                    $path . '/value',
                );
            }
        }

        return array_values($diagnostics);
    }

    private function block(Node $node, ?Node $other, string $path): void
    {
        if ($other === null || !isset($this->lost[$path])) {
            return;
        }
        $children = $this->read->childList($node);
        // C2-I-023: a line comment that starts a paragraph takes the paragraph.
        $taken = $other instanceof Comment && $this->holdsInlines($children);
        $read = $taken ? [$other] : $this->read->childList($other);
        if (!$taken && $node->type() !== $other->type()) {
            return;
        }
        $this->inCell = $this->inCell || $node instanceof TableCell;
        if ($this->holdsInlines($children)) {
            $this->content($node, $path, new ReadLeaves($this->read, $read));
        } elseif (count($children) === count($read) && !$this->losesBlock($children, $path)) {
            foreach ($children as $at => $child) {
                $this->block($child, $read[$at], $path . '/children/' . $at);
            }
        } else {
            $this->blocks($children, $path, new ReadLeaves($this->read, $read));
        }
        $this->inCell = $this->inCell && !$node instanceof TableCell;
        $caption = $this->read->node($node, 'caption');
        if ($caption !== null) {
            $this->block($caption, $this->read->node($other, 'caption'), $path . '/caption');
        }
    }

    /**
     * Whether a block is lost, so that the positions of the read-back need not be those of the supplied blocks.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     */
    private function losesBlock(array $children, string $path): bool
    {
        foreach ($children as $at => $_) {
            if ($this->lost[$path . '/children/' . $at] ?? false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Blocks that read back as another number of blocks.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\ReadLeaves $leaves
     */
    private function blocks(array $nodes, string $path, ReadLeaves $leaves): void
    {
        foreach ($nodes as $at => $node) {
            $children = $this->read->childList($node);
            $below = $path . '/children/' . $at;
            // C2-I-024: the line comment in front of a lost one holds it.
            $isHeld = $this->isSettled && ($this->lost[$below] ?? false);
            if ($node instanceof Comment && !($isHeld && $node->form === CommentForm::Line)) {
                $leaves->comment();
            }
            if ($children === []) {
                $leaves->exact = false;

                continue;
            }
            if (!$this->holdsInlines($children)) {
                $inCell = $this->inCell;
                $this->inCell = $inCell || ($this->isSettled && $node instanceof TableCell);
                $this->blocks($children, $below, $leaves);
                $this->inCell = $inCell;

                continue;
            }
            $changed = $this->changed;
            $this->changed = [];
            // C2-W-124: a block that reads back as none takes nothing of the block behind it.
            $vanished = $this->vanished->has($node);
            $aligned = $this->content($node, $below, $vanished ? new ReadLeaves($this->read, []) : $leaves);
            // A lost block without content has one loss, its own.
            foreach (($this->lost[$below] ?? true) ? [] : $this->changed as $field => $kind) {
                $changed[$field] = $kind;
            }
            $this->changed = $changed;
            if (!$aligned) {
                return;
            }
            $leaves->exact = $leaves->exact && $vanished;
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    private function holdsInlines(array $children): bool
    {
        foreach ($children as $child) {
            if (!$child instanceof Comment) {
                return $child instanceof SnippetUse ? $child->mode === SnippetMode::Inline
                    : in_array($child->type(), NodeType::INLINE, true);
            }
        }

        return false;
    }

    private function content(Node $node, string $path, ReadLeaves $leaves): bool
    {
        $this->open = null;
        $this->takesBreak = false;
        $this->keepsLead = $node instanceof Line;

        $nodes = $this->read->childList($node);
        // C2-B-024: a comment that ends the line of a line block leaves it, so the text before it ends the line.
        $last = $node instanceof Line ? count($nodes) - 1 : 0;
        while ($last > 0 && $this->read->string($nodes[$last], 'form') === 'line') {
            unset($nodes[$last]);
            $last--;
        }

        return $this->inlines($nodes, $path . '/children', $leaves, true);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\ReadLeaves $leaves
     * @param bool $endsLine Whether the end of `$nodes` ends the line.
     *
     * @return bool False where the read-back does not hold the text.
     */
    private function inlines(array $nodes, string $path, ReadLeaves $leaves, bool $endsLine): bool
    {
        $count = count($nodes);
        $behind = 0;
        for ($at = 0; $at < $count; $at++) {
            $node = $nodes[$at];
            if (!$node instanceof Text) {
                $this->glued = $this->isGlued($nodes[$at - 1] ?? null);
                $ends = $node instanceof InlineExtension && $this->endsLine($nodes, $at + 1, $endsLine);
                if (!$this->inline($node, $path . '/' . $at, $leaves, $ends)) {
                    return false;
                }
                if (($this->takesBreak || $this->open !== null) && $this->spansLines($node, $path . '/' . $at)) {
                    $this->open = null;
                    $this->takesBreak = false;
                }

                continue;
            }
            $run = $this->joined($node, $nodes, $at, $path);
            $at += count($run) - 1;
            $behind = $this->behindBlanks($nodes, max($behind, $at + 1));
            if (!$this->run($run, $path, $leaves, $this->endsLine($nodes, $behind, $endsLine))) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-W-151: a text of only blanks is dropped at the end of a line, so the node behind it ends the line or not.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    private function behindBlanks(array $nodes, int $at): int
    {
        while (($nodes[$at] ?? null) instanceof Text && trim($nodes[$at]->value, self::BLANK) === '') {
            $at++;
        }

        return $at;
    }

    /**
     * Whether what stands from `$at` on ends the line of what stands before it.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param bool $endsLine Whether the end of `$nodes` ends the line.
     */
    private function endsLine(array $nodes, int $at, bool $endsLine): bool
    {
        $next = $nodes[$this->behindBlanks($nodes, $at)] ?? null;

        return $next === null ? $endsLine : $next instanceof SoftBreak;
    }

    /**
     * The values of the texts that read back as one text with the node at `$at`, by position.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Text $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param string $path
     *
     * @return non-empty-array<int, string>
     */
    private function joined(Text $node, array $nodes, int $at, string $path): array
    {
        $run = [$at => $node->value];
        while ($this->joins($node, $path . '/' . $at)) {
            $node = $nodes[++$at] ?? null;
            if (!$node instanceof Text || !$this->joins($node, $path . '/' . $at)) {
                break;
            }
            $run[$at] = $node->value;
        }

        return $run;
    }

    /**
     * C2-A-040: whether the text has no field but its value. A field the writer left out is in its losses alone.
     */
    private function joins(Text $node, string $path): bool
    {
        foreach (LineEndBlanks::KEEPING_FIELDS as $field) {
            if ($this->read->has($node, $field) || isset($this->lost[$path . '/' . $field])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\ReadLeaves $leaves
     * @param bool $endsLine Whether the end of an extension ends the line.
     */
    private function inline(Node $node, string $path, ReadLeaves $leaves, bool $endsLine): bool
    {
        $lost = $this->lost[$path] ?? false;
        if ($node instanceof Comment && !$this->isTakenWhole($node)) {
            $this->comment($node, $path, $leaves);
        } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
            if ($node instanceof HardBreak && ($this->takesBreak || ($this->glued && $this->open !== null))) {
                $this->gone[$path] = Kinds::name($node);
            }
            $this->lineBreak($leaves, $node instanceof HardBreak && !$this->glued && $this->held === 0);
        } elseif ($node instanceof Ruby) {
            return $this->ruby($node, $path, $leaves, $this->takes($node, $path) || $lost);
        } elseif ($node instanceof InlineExtension && $lost) {
            $fallback = $this->read->nodes($node, 'fallback');
            // The name and the brackets of a lost extension without a fallback stand in the text.
            $isBare = !$this->isSettled || $fallback !== null;
            $this->delimiter($leaves, $isBare, $fallback !== null);
            $aligned = $this->inlines(
                $fallback ?? $this->read->childList($node),
                $path . ($fallback === null ? '/children' : '/fallback'),
                $leaves,
                $endsLine,
            );
            $this->delimiter($leaves, $isBare, $isBare);

            return $aligned;
        } elseif (!$leaves->isAtom($node)) {
            return $this->container($node, $path, $leaves, $lost);
        } elseif ($this->takes($node, $path)) {
            $this->open = $this->onOneLine($node) ? $this->open : null;
            $this->delimiter($leaves, false, false);
        } elseif (!$node instanceof SmallCaps) {
            $this->open = null;
            $leaves->atom($node->type());
        }

        return true;
    }

    /**
     * C2-I-024: whether a line comment is open and takes the braced comment `$node` as it takes any other node.
     */
    private function isTakenWhole(Comment $node): bool
    {
        return $this->isSettled && $this->open !== null && $node->form === CommentForm::Braced;
    }

    private function container(Node $node, string $path, ReadLeaves $leaves, bool $lost): bool
    {
        $isSilent = $node instanceof SmallCaps;
        $lost = $this->takes($node, $path) || $lost;
        // C2-B-135: in a line of a line block a line comment is text, which takes no closer.
        if (!$lost && !$isSilent && !$this->keepsLead && $this->ends->inComment($node, $path, $this->inCell) === true) {
            // In a cell the value of the comment names this loss.
            if (!$this->inCell) {
                $this->gone[$path] = Kinds::name($node);
            }
            $lost = true;
        }
        // The delimiters of a lost node stand in the text. Small caps have none.
        $bare = !$lost || $isSilent;
        $covers = $this->covers($lost && !$bare);
        $this->delimiter($leaves, $bare, $isSilent);
        if (!$isSilent) {
            $leaves->enter();
        }
        $holds = in_array($this->read->kind($node), CellMarks::SPLIT, true) ? 0 : 1;
        $this->held += $holds;
        $aligned = $this->inlines($this->read->childList($node), $path . '/children', $leaves, false);
        $this->held -= $holds;
        $this->delimiter($leaves, $bare, $isSilent);
        $this->changed = $covers ?? $this->changed;

        return $aligned;
    }

    /**
     * C2-I-024: whether the open line comment holds the start of the spelling of the node, which is lost then.
     */
    private function takes(Node $node, string $path): bool
    {
        if ($this->open === null || $this->open->atEnd() || $node instanceof SmallCaps) {
            return false;
        }
        $this->gone[$path] = Kinds::name($node);
        $this->losesValue($this->open);

        return true;
    }

    /**
     * Whether the source of the node has a line end outside its children, which ends an open line comment.
     */
    private function spansLines(Node $node, string $path): bool
    {
        if ($this->inCell || ($node instanceof Comment && $this->read->string($node, 'form') === 'line')) {
            return false;
        }

        // The fallback of a lost extension has no source of its own.
        return !($node instanceof InlineExtension && ($this->lost[$path] ?? false)) && $this->ends->hasLineFeed($node);
    }

    /**
     * A comment that took what stands behind it has another value.
     */
    private function losesValue(OpenComment $open): void
    {
        if (!($this->lost[$open->path] ?? false)) {
            $this->changed[$open->path] = 'comment';
        }
    }

    private function lineBreak(ReadLeaves $leaves, bool $endsRow): void
    {
        // In a cell only a hard break outside a form that no row crosses ends a row. An open comment takes the space of any other break.
        if ($this->inCell) {
            $leaves->exact = false;
            if (!$endsRow && $this->open?->take(' ') === true) {
                return;
            }
        } else {
            $leaves->lineBreak();
        }
        $this->open = null;
        $this->takesBreak = false;
    }

    /**
     * The changes so far, where the loss of a node that a comment took covers its texts. Those of its texts are dropped.
     *
     * @return array<string, string>|null
     */
    private function covers(bool $lost): ?array
    {
        if (!$lost || $this->open === null) {
            return null;
        }
        $changed = $this->changed;
        $this->changed = [];

        return $changed;
    }

    /**
     * Passes a delimiter: `$bare` where the read-back has none in its text, `$silent` where the source has none.
     */
    private function delimiter(ReadLeaves $leaves, bool $bare, bool $silent): void
    {
        $leaves->exact = $leaves->exact && $bare;
        if ($this->open !== null && !$silent) {
            $this->open->exact = false;
        }
    }

    /**
     * Whether the spelling of an atom surely has no line end, so that an open line comment goes on behind it.
     */
    private function onOneLine(Node $node): bool
    {
        if ($node instanceof NonBreakingSpace) {
            return true;
        }
        $value = $this->read->string($node, 'value') ?? $this->read->string($node, 'alt')
            ?? $this->read->string($node, 'target') ?? $this->read->string($node, 'raw') ?? $this->read->string($node, 'source');

        if ($this->isSettled) {
            // An attribute block is one line (C2-I-028).
            $value ??= $this->read->string($node, 'key');

            return $value !== null && !str_contains($value, "\n");
        }

        return $value !== null && !str_contains($value, "\n") && !$this->read->has($node, 'attrs');
    }

    private function ruby(Ruby $node, string $path, ReadLeaves $leaves, bool $lost): bool
    {
        $covers = $this->covers($lost);
        foreach ($node->pairs as $at => $pair) {
            foreach (['base', 'annotation'] as $slot) {
                if (!$lost) {
                    $leaves->enter();
                }
                $holds = $slot === 'annotation' ? 1 : 0;
                $this->held += $holds;
                $aligned = $this->inlines($this->read->nodes($pair, $slot) ?? [], $path . '/pairs/' . $at . '/' . $slot, $leaves, false);
                $this->held -= $holds;
                if (!$aligned) {
                    return false;
                }
                // The parentheses of a lost ruby stand in the text.
                $this->open = $lost && $covers === null && !$this->isSettled ? null : $this->open;
                $this->delimiter($leaves, !$lost, false);
            }
        }
        $this->changed = $covers ?? $this->changed;

        return true;
    }

    private function comment(Comment $node, string $path, ReadLeaves $leaves): void
    {
        // C2-B-135: a line of a line block has no line comment, so the next one that reads back is another node.
        if ($this->isSettled && $this->keepsLead && $node->form === CommentForm::Line) {
            return;
        }
        $value = $this->plain(trim(str_replace("\n", ' ', $node->value), self::BLANK));
        if ($this->open !== null) {
            if ($this->open->takeComment($value)) {
                $this->gone[$path] = Kinds::name($node);
            } else {
                $this->open = null;
            }
            $leaves->exact = $leaves->exact && $this->open !== null;

            return;
        }
        $read = $leaves->comment();
        // C2-I-024: a braced comment ends at its delimiter.
        if ($read === null || $this->read->string($node, 'form') !== 'line') {
            return;
        }
        $this->takesBreak = str_ends_with($read, '\\');
        $held = $this->plain(ltrim(str_replace("\n", ' ', $read), self::BLANK));
        if ($held !== $value && str_starts_with($held, $value)) {
            // The writer folds a line feed that ends the value to a blank.
            $folded = str_ends_with($node->value, "\n") && ($held[strlen($value)] ?? '') === ' ' ? 1 : 0;
            $this->open = new OpenComment(substr($held, strlen($value) + $folded), $path, $value === '');
        }
    }

    private function isGlued(?Node $before): bool
    {
        return $before instanceof Comment && $this->read->string($before, 'form') === 'line' && CellLines::endsInBreak($before->value);
    }

    private function plain(string $text): string
    {
        return str_replace('\\', '', $text);
    }

    /**
     * @param array<int, string> $run The values of adjacent texts by position.
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\ReadLeaves $leaves
     * @param bool $endsLine
     */
    private function run(array $run, string $path, ReadLeaves $leaves, bool $endsLine): bool
    {
        $value = implode('', $run);
        $this->cursor = [(int)array_key_first($run), 0];
        $lines = $this->inCell ? [str_replace("\n", ' ', $value)] : explode("\n", $value);
        $last = count($lines) - 1;
        $offset = 0;
        foreach ($lines as $at => $line) {
            if ($at > 0) {
                $this->takesBreak = false;
                $leaves->lineBreak();
            }
            $ends = $at < $last || $endsLine;
            $kept = $ends ? strlen(rtrim($line, self::BLANK)) : strlen($line);
            if ($this->open !== null) {
                $this->consume($this->open, $run, $path, $leaves, $line, $kept);
                $this->open = $at < $last ? null : $this->open;
            } elseif ($line !== '') {
                $ranges = $this->lostRanges($line, $kept, $leaves);
                if ($ranges === null) {
                    if (!$this->isSettled) {
                        return false;
                    }
                    // The next comment gives the place back.
                    $leaves->exact = false;
                    $ranges = [];
                }
                foreach ($this->isSettled ? [] : $ranges as [$from, $to]) {
                    $this->change($run, $path, $offset + $from, $offset + min($to, $kept));
                }
            }
            $offset += strlen($line) + 1;
        }

        return true;
    }

    /**
     * The first line of a run behind an open line comment.
     *
     * @param \MarkupCarve\Carve\Writer\OpenComment $open
     * @param array<int, string> $run
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\ReadLeaves $leaves
     * @param string $line
     * @param int $kept
     */
    private function consume(OpenComment $open, array $run, string $path, ReadLeaves $leaves, string $line, int $kept): void
    {
        if (!$open->take($line) && !($this->isSettled && $this->takesBehind($open, $line))) {
            $this->open = null;
            $leaves->exact = false;

            return;
        }
        if ($kept > 0) {
            $this->losesValue($open);
            $this->change($run, $path, 0, $kept);
        }
    }

    /**
     * A text can also stand in a node that the comment took in front of it, so the cursor may be too far in front.
     */
    private function takesBehind(OpenComment $open, string $line): bool
    {
        $open->exact = false;

        return $open->take($line);
    }

    /**
     * @return list<array{int, int}>|null The byte ranges of the line that the read-back lacks, null where it has another text.
     */
    private function lostRanges(string $line, int $kept, ReadLeaves $leaves): ?array
    {
        $core = trim($line, self::BLANK . "\r");
        if ($core === '') {
            return $kept > 0 && $leaves->exact ? $leaves->blanks($line) : [];
        }
        $around = $leaves->text($core, $line);
        if ($around === null) {
            return null;
        }
        $lead = (int)strpos($line, $core);
        $end = $lead + strlen($core);
        $common = min($lead, strlen($around));
        $shared = strspn(
            strrev(substr($line, $lead - $common, $common)) ^ strrev(substr($around, strlen($around) - $common)),
            "\0",
        );

        return [[0, $this->keepsLead ? 0 : $lead - $shared], [$end + $leaves->shared(substr($line, $end)), strlen($line)]];
    }

    /**
     * Reports each text of the run with a byte in the range. The ranges of a run come in order.
     *
     * @param array<int, string> $run
     * @param string $path
     * @param int $from
     * @param int $to
     */
    private function change(array $run, string $path, int $from, int $to): void
    {
        if ($from >= $to) {
            return;
        }
        [$at, $start] = $this->cursor;
        for (; isset($run[$at]) && $start < $to; $at++) {
            $this->cursor = [$at, $start];
            $end = $start + strlen($run[$at]);
            if (max($start, $from) < $end) {
                $this->changed[$path . '/' . $at] = 'text';
                if ($this->open !== null) {
                    $this->taken[$path . '/' . $at] = true;
                }
            }
            $start = $end;
        }
    }
}

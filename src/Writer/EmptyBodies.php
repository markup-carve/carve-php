<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-057: an item, a description or a term without content is written as its marker and an empty line comment. The
 * comment stands in for the content before the write, so the read-back compares the list around it as it is written. The
 * blank blocks and line breaks that open any other body are taken out before the write, so its first content takes the
 * place behind the marker (C2-W-117). The line breaks that open a heading are taken out as well, since its marker alone
 * on a line reads back as text.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class EmptyBodies
{
    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> The loss of each empty body and of each block that is taken
     * out, and of what they held, by path.
     */
    private array $lost = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic> The losses of the fields in them.
     */
    private array $lostFields = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic> The loss of the value of each text that lost a line break, by
     * the path of the value.
     */
    private array $lostValues = [];

    /**
     * @var array<string, true> The paths of the comments, which the supplied tree does not have.
     */
    private array $comments = [];

    /**
     * @var array<string, true> The paths of the footnotes without content, whose marker alone reads back as text.
     */
    private array $notes = [];

    /**
     * @var array<string, true> The paths of the headings that are left out for what they hold.
     */
    private array $blankHeadings = [];

    /**
     * @var array<string, true> The paths of the headings that open a body, where the loss of small caps covers the breaks in them.
     */
    private array $openers = [];

    private readonly LineStarts $headingStarts;

    /**
     * The rules for the block that the walk takes nodes out of, `$headingStarts` in a heading.
     */
    private LineStarts $starts;

    /**
     * Whether the loss of small caps covers the breaks in them.
     */
    private bool $capsCover = true;

    private LeadCuts $cuts;

    public function __construct(private readonly NodeRead $read)
    {
        $this->cuts = new LeadCuts();
        $this->headingStarts = new LineStarts($read, true);
        $this->starts = new LineStarts($read, false);
    }

    /**
     * Whether `$node` is a body that this class changes or reports.
     */
    public function mayChange(Node $node): bool
    {
        if ($node instanceof Heading) {
            return $this->headingStarts->mayOpenBlank($node->children)
                && ($this->isBrokenHeading($node) || $this->isBlankHeading($node));
        }

        return $this->isEmpty($node) || $this->isEmptyNote($node) || $this->leadCounts($node) !== [];
    }

    /**
     * Whether `$node` is a heading with a line break between its marker and its first content.
     */
    private function isBrokenHeading(Node $node): bool
    {
        return $node instanceof Heading && $this->headingStarts->opensWithBreak($this->headingNodes($node));
    }

    private function isEmptyHeading(Heading $node): bool
    {
        return $this->headingStarts->areBlank($this->headingNodes($node));
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function headingNodes(Heading $heading): array
    {
        return $this->headingStarts->withWholeLineEnds($heading->children);
    }

    /**
     * Whether `$node` is a heading without content that the write does not leave out by itself.
     */
    private function isBlankHeading(Node $node): bool
    {
        return $node instanceof Heading && $this->isEmptyHeading($node)
            && $this->headingStarts->holdsUnseenBlank($this->headingNodes($node));
    }

    private function isEmptyNote(Node $node): bool
    {
        return $node instanceof Footnote && $this->areBare($node->children);
    }

    /**
     * Whether the tree of the last `filled()` has a footnote without content. The write leaves it as it is.
     */
    public function hasEmptyNotes(): bool
    {
        return $this->notes !== [];
    }

    /**
     * Whether `$node` is an item, a description or a term that is left with no content.
     */
    private function isEmpty(Node $node): bool
    {
        return match (true) {
            $node instanceof DefinitionTerm => $this->starts->areBlank($node->children),
            $node instanceof ListItem, $node instanceof DefinitionDescription => $this->areBare($node->children),
            default => false,
        };
    }

    /**
     * Whether each of the blocks writes nothing.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     */
    private function areBare(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (!$this->isBare($block)) {
                return false;
            }
        }

        return true;
    }

    private function isBare(BlockContent $block): bool
    {
        return match (true) {
            $block instanceof Paragraph => $block->caption === null && $this->starts->areBlank($block->children),
            $block instanceof Heading => $this->isEmptyHeading($block),
            $block instanceof ListNode, $block instanceof DefinitionList => $block->children === [],
            default => ($inner = $this->unwrapped($block)) !== null && $this->areBare($inner),
        };
    }

    /**
     * The blocks that the writer writes in the place of `$block`, null where it has a form of its own.
     *
     * @return array<\MarkupCarve\Carve\Ast\BlockContent>|null
     */
    private function unwrapped(?BlockContent $block): ?array
    {
        return match (true) {
            $block instanceof Section => $block->children,
            $block instanceof BlockExtension && $block->source === null => $block->fallback,
            default => null,
        };
    }

    /**
     * How many bare blocks stand before the first content of the item, description or footnote `$node`, and before the first content of
     * each section or extension that gives that content. Empty where there are none and no line break opens the content, or
     * where the body is empty.
     *
     * @return list<int>
     */
    private function leadCounts(Node $node): array
    {
        if (!$node instanceof ListItem && !$node instanceof DefinitionDescription && !$node instanceof Footnote) {
            return [];
        }
        $counts = [];
        $blocks = $node->children;
        do {
            $count = 0;
            while (isset($blocks[$count]) && $this->isBare($blocks[$count])) {
                $count++;
            }
            $first = $blocks[$count] ?? null;
            $counts[] = $count;
            $blocks = $this->unwrapped($first);
        } while ($blocks !== null);

        return $first !== null && (array_sum($counts) > 0 || $this->startsWithBreak($first)) ? $counts : [];
    }

    private function startsWithBreak(BlockContent $block): bool
    {
        return $block instanceof Heading ? $this->isBrokenHeading($block)
            : $block instanceof Paragraph && $this->starts->opensWithBreak($block->children);
    }

    /**
     * The tree with an empty line comment in each empty body and without the blank blocks that open a body, null where it
     * has neither.
     */
    public function filled(Document $tree): ?Document
    {
        $this->lost = [];
        $this->lostFields = [];
        $this->lostValues = [];
        $this->comments = [];
        $this->notes = [];
        $this->openers = [];
        $this->blankHeadings = [];
        $this->cuts = new LeadCuts();
        $copy = $this->changed($tree, '', $this->fill(...));

        return $copy instanceof Document ? $copy : null;
    }

    /**
     * The path in the filled tree, null for a node that left it.
     */
    public function filledPath(string $path): ?string
    {
        for ($above = $path; $above !== ''; $above = substr($above, 0, (int)strrpos($above, '/'))) {
            if (isset($this->comments[$above . '/children/0'])) {
                return $above === $path ? $this->cuts->writtenPath($path) : null;
            }
        }

        return $this->cuts->writtenPath($path);
    }

    /**
     * `$written`, the write of the filled tree, with its losses at the paths of the supplied tree.
     */
    public function located(WriteResult $written): WriteResult
    {
        return $this->cuts->located($written);
    }

    /**
     * The located losses, with those of the blank content in place of any entry at it or at a comment.
     */
    public function withLosses(Document $tree, WriteResult $written): WriteResult
    {
        $isKept = function (Diagnostic $entry): bool {
            $path = (string)$entry->path;
            $isLost = $entry->code->value === 'structure-unspellable' && isset($this->lost[$path]);

            return !$isLost && !isset($this->lostValues[$path]) && !isset($this->comments[(string)preg_replace('~/value$~D', '', $path)]);
        };
        $kept = array_filter($written->diagnostics, $isKept);

        $lost = [...array_values($this->lost), ...$this->lostFields, ...$kept, ...array_values($this->lostValues)];

        return new WriteResult($written->source, EntryOrder::sort($tree, $lost));
    }

    /**
     * C2-X-023: the tree without the sources of the extensions that `$written` reports, null where that neither leaves a
     * caption blank or a body empty or with a blank start nor brings in such a body.
     */
    public function withoutRefusedSources(Document $tree, WriteResult $written): ?Document
    {
        $refused = [];
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $refused[(string)$entry->path] = true;
            }
        }
        if ($refused === []) {
            return null;
        }
        $drop = function (Node $node, string $path) use ($refused, &$drop): ?Node {
            $isExtension = $node instanceof BlockExtension || $node instanceof InlineExtension;
            if (!$isExtension || $node->source === null || !isset($refused[$path])) {
                return null;
            }
            $bare = $this->read->with($node, ['source' => null]);

            return $this->changed($bare, $path, $drop, false) ?? $bare;
        };
        $copy = $this->changed($tree, '', $drop, false);

        return $copy instanceof Document && ($this->touchesBlankBody($tree, $copy) || $this->blanksCaption($tree, $copy)) ? $copy : null;
    }

    /**
     * Whether a caption with content in `$tree` writes nothing but blanks in `$copy`, so its marker would stand alone.
     */
    private function blanksCaption(Document $tree, Document $copy): bool
    {
        return $this->blankCaptions($copy) > $this->blankCaptions($tree);
    }

    private function blankCaptions(Document $tree): int
    {
        $blanks = new BlankNodes($this->read);
        $count = 0;
        foreach ((new NodeWalker($tree))->all() as $node) {
            $blocks = $node instanceof Caption ? $this->read->childList($node) : [];
            $isBlank = fn (Node $block): bool => $block instanceof Paragraph && $blanks->areBlank($this->read->childList($block));
            $count += count(array_filter($blocks, $isBlank));
        }

        return $count;
    }

    /**
     * Whether an empty body or a blank start of a body of `$copy` is not one of `$tree`.
     */
    private function touchesBlankBody(Document $tree, Document $copy): bool
    {
        $before = new self($this->read);
        $before->filled($tree);
        $after = new self($this->read);
        $after->filled($copy);

        // A comment and a block that is taken out can have the same path.
        return array_diff_key($after->comments, $before->comments) !== []
            || array_diff_key($after->notes, $before->notes) !== []
            || array_diff_key($after->blankHeadings, $before->blankHeadings) !== []
            || array_diff_key($after->cuts->removed(), $before->cuts->removed()) !== []
            || array_diff_key($after->lostValues, $before->lostValues) !== [];
    }

    private function fill(Node $node, string $path): ?Node
    {
        if ($this->isEmptyNote($node)) {
            $this->lost[$path] = $this->loss($node, $path);
            $this->notes[$path] = true;

            return null;
        }
        if ($node instanceof Heading) {
            return $this->heading($node, $path);
        }
        if (!$this->isEmpty($node)) {
            $counts = $this->leadCounts($node);

            if ($counts === []) {
                return null;
            }
            $this->markOpener($node, $path, $counts);
            $filled = $this->changedBelow($node, $path, $this->fill(...)) ?? $node;

            return $this->withoutLeads($filled, $path, $counts);
        }
        $this->lost[$path] = $this->loss($node, $path);
        $this->comments[$path . '/children/0'] = true;
        if (!$node instanceof DefinitionTerm) {
            $this->loseBlocks($this->read->childList($node), $path . '/children', true);
        }
        array_push($this->lostFields, ...$this->fieldLosses($node, $path));

        return $this->read->withChildren($node, [new Comment(CommentForm::Line, '')]);
    }

    /**
     * `$node` without the first blocks of its list, as many as the first of `$counts`. The other counts are those of the
     * section or extension behind them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param non-empty-list<int> $counts
     */
    private function withoutLeads(Node $node, string $path, array $counts): Node
    {
        $field = $node instanceof BlockExtension ? 'fallback' : 'children';
        $list = $path . '/' . $field;
        $blocks = $node instanceof BlockExtension ? $this->nodesOf($node->fallback) : $this->read->childList($node);
        $count = array_shift($counts);
        $leads = array_slice($blocks, 0, $count);
        $kept = array_slice($blocks, $count);
        $this->loseBlocks($leads, $list, false);
        foreach ($leads as $at => $lead) {
            array_push($this->lostFields, ...$this->fieldLosses($lead, $list . '/' . $at));
        }
        $this->cuts->add($list, $count);
        if ($counts !== []) {
            $kept[0] = $this->withoutLeads($kept[0], $list . '/' . $count, $counts);
        } elseif ($kept[0] instanceof Paragraph && $this->startsWithBreak($kept[0])) {
            $inline = $this->withoutBreaks($kept[0]->children, $list . '/' . $count . '/children', false);
            $kept[0] = $this->read->withChildren($kept[0], $inline);
        }

        return $this->read->with($node, [$field => $kept]);
    }

    /**
     * Records the path of the first content of the body `$node`, behind the blocks that `$counts` counts.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param non-empty-list<int> $counts
     */
    private function markOpener(Node $node, string $path, array $counts): void
    {
        foreach ($counts as $count) {
            $isExtension = $node instanceof BlockExtension;
            $path .= ($isExtension ? '/fallback/' : '/children/') . $count;
            $node = ($isExtension ? $this->nodesOf($node->fallback) : $this->read->childList($node))[$count];
        }
        $this->openers[$path] = true;
    }

    private function heading(Heading $heading, string $path): ?Node
    {
        if (!$this->headingStarts->mayOpenBlank($heading->children)) {
            return null;
        }
        if ($this->isBlankHeading($heading)) {
            $this->blankHeadings[$path] = true;
            $this->lost[$path] = $this->loss($heading, $path);
            $this->loseInline($this->read->childList($heading), $path . '/children', false);
            array_push($this->lostFields, ...$this->fieldLosses($heading, $path));

            return $this->read->withChildren($heading, []);
        }

        return $this->isBrokenHeading($heading) ? $this->withoutLeadBreaks($heading, $path) : null;
    }

    /**
     * C2-W-035, C2-W-117: `$heading` without the line breaks behind its marker. Each one is reported, with its first field.
     */
    private function withoutLeadBreaks(Heading $heading, string $path): Node
    {
        $outer = $this->starts;
        $this->starts = $this->headingStarts;
        $this->capsCover = isset($this->openers[$path]);
        $nodes = $this->headingNodes($heading);
        foreach ($nodes as $at => $node) {
            if ($node !== $heading->children[$at]) {
                $this->loseValue($path . '/children/' . $at);
            }
        }
        $inline = $this->withoutBreaks($nodes, $path . '/children', false);
        $this->starts = $outer;
        $this->capsCover = true;

        return $this->read->withChildren($heading, $inline);
    }

    /**
     * Loses the first field of the break `$node`, as `InlineRules4::loseAtomAttributes()` does.
     */
    private function loseBreakField(SoftBreak $node, string $path): void
    {
        foreach (UnhostedFields::TEXT_FIELDS as $field) {
            if ($this->read->has($node, $field)) {
                $this->loseField($node, $path, $field);

                return;
            }
        }
    }

    private function loseField(Node $node, string $path, string $field): void
    {
        $losses = new State([], false, false);
        $losses->lose($path, Kinds::name($node), $field);
        array_push($this->lostFields, ...$losses->losses);
    }

    /**
     * The inline nodes at `$list` without the line breaks that open them, and without the blank nodes in front of those.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param string $list
     * @param bool $inCaps
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function withoutBreaks(array $nodes, string $list, bool $inCaps): array
    {
        $content = 0;
        while ($this->starts->areBlank([$nodes[$content]])) {
            $content++;
        }
        $first = $nodes[$content];
        $count = $content;
        $kept = $this->nodesOf($nodes);
        if (!$this->starts->opensWithBreak([$first])) {
            while ($count > 0 && !$this->starts->breaksLine($nodes[$count - 1])) {
                $count--;
            }
            while ($count > 0 && $this->splitsText($nodes[$count])) {
                $count++;
            }
        } elseif ($first instanceof Text) {
            $this->loseValue($list . '/' . $content);
            $kept[$content] = $this->read->with($first, ['value' => substr($first->value, $this->starts->openingBreaks($first->value))]);
        } elseif ($first instanceof SmallCaps || $first instanceof InlineExtension) {
            $field = $first instanceof InlineExtension && $first->fallback !== null ? 'fallback' : 'children';
            $below = $list . '/' . $content . '/' . $field;
            $inner = $this->withoutBreaks($this->starts->inner($first) ?? [], $below, $first instanceof SmallCaps);
            $kept[$content] = $this->read->with($first, [$field => $inner]);
        }
        $taken = array_slice($kept, 0, $count);
        $this->loseInline($taken, $list, true, $inCaps);
        $this->loseValues(array_slice($nodes, 0, $count), $list);
        foreach ($taken as $at => $node) {
            array_push($this->lostFields, ...$this->fieldLosses($node, $list . '/' . $at));
        }
        $this->cuts->add($list, $count);

        return array_slice($kept, $count);
    }

    /**
     * Whether `$node` is an empty text whose `metadata` parts the text of a heading, so that the heading would not compare
     * with its read-back.
     */
    private function splitsText(InlineContent $node): bool
    {
        return $this->starts->inHeading && $node instanceof Text && $node->value === '' && $node->metadata !== null;
    }

    /**
     * Loses the values of the texts with a line feed in the blank `$nodes`, and the `metadata` of each text, which only the
     * write of the text reports.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param string $path
     */
    private function loseValues(array $nodes, string $path): void
    {
        foreach ($nodes as $at => $node) {
            $below = $path . '/' . $at;
            if ($node instanceof Text && $this->starts->breaksLine($node)) {
                $this->loseValue($below);
            }
            if ($node instanceof Text && $node->metadata !== null) {
                $this->loseField($node, $below, 'metadata');
            }
            $field = $node instanceof InlineExtension && $node->fallback !== null ? 'fallback' : 'children';
            $this->loseValues($this->starts->inner($node) ?? [], $below . '/' . $field);
        }
    }

    private function loseValue(string $path): void
    {
        $this->lostValues[$path . '/value'] = new Diagnostic(
            new RecordCode('field-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            'Carve source cannot spell the field value of a text node here',
            $path . '/value',
        );
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $blocks Blocks that write nothing.
     * @param string $path
     * @param bool $inEmptyBody Whether the loss of an empty body covers that of a paragraph.
     */
    private function loseBlocks(array $blocks, string $path, bool $inEmptyBody): void
    {
        foreach ($blocks as $at => $block) {
            $below = $path . '/' . $at;
            $losesInline = $block instanceof Paragraph && $this->losesContent($block);
            if (!$losesInline || !$inEmptyBody) {
                $this->lost[$below] = $this->loss($block, $below);
            }
            if ($block instanceof Paragraph || $block instanceof Heading) {
                $this->loseInline($this->read->childList($block), $below . '/children', $losesInline);
            } elseif ($block instanceof BlockExtension) {
                $this->loseBlocks($this->nodesOf($block->fallback), $below . '/fallback', $inEmptyBody);
            } elseif ($block instanceof Section) {
                $this->loseBlocks($this->read->childList($block), $below . '/children', $inEmptyBody);
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes Inline nodes that write nothing.
     * @param string $path
     * @param bool $isAll Whether each node but a text is lost, not only the extensions and what they hold.
     * @param bool $isCaps Whether the nodes are those of small caps, whose loss names the breaks in them.
     */
    private function loseInline(array $nodes, string $path, bool $isAll, bool $isCaps = false): void
    {
        foreach ($nodes as $at => $node) {
            $below = $path . '/' . $at;
            $isExtension = $node instanceof InlineExtension;
            $isNamed = $node instanceof Text || ($isCaps && $this->capsCover && $node instanceof SoftBreak);
            if ($isExtension || $node instanceof Link || ($isAll && !$isNamed)) {
                $this->lost[$below] = $this->loss($node, $below);
                if ($this->starts->inHeading && $node instanceof SoftBreak) {
                    $this->loseBreakField($node, $below);
                } elseif (($node instanceof Link || $node instanceof Ruby) && $node->dir !== null) {
                    $this->loseField($node, $below, 'dir');
                }
            }
            if ($isExtension) {
                $this->loseSlots($node, $below);
                $step = $node->fallback === null ? 'children' : 'fallback';
                $this->loseInline($this->nodesOf($node->fallback ?? $node->children), $below . '/' . $step, true);
            } elseif ($node instanceof SmallCaps) {
                $this->loseInline($this->read->childList($node), $below . '/children', $isAll, true);
            } else {
                // The loss of a pair names no extension in it.
                $this->loseInline($this->read->childList($node), $below . '/children', false);
            }
        }
    }

    /**
     * Loses the fields in the slots of an extension that is left out, as `OmittedNodes` does.
     */
    private function loseSlots(InlineExtension $node, string $path): void
    {
        if ($node->slots === null) {
            return;
        }
        $losses = new State([], false, false);
        (new FieldLossScan($losses))->scanSlots($node, $path);
        array_push($this->lostFields, ...$losses->losses);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $values
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodesOf(array $values): array
    {
        return array_filter($values, static fn (BlockContent|InlineContent $value): bool => $value instanceof Node);
    }

    /**
     * The losses of the fields in the body or block `$node`, which the write never meets.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function fieldLosses(Node $node, string $path): array
    {
        $fallbacks = $this->lost;
        if ($node instanceof DefinitionTerm) {
            // The loss of a term covers the nodes in it.
            $held = new self($this->read);
            $held->loseInline($this->read->childList($node), $path . '/children', true);
            $fallbacks += $held->lost;
        }

        return (new UnhostedFields($this->read, false))->lossesBelow($node, $path, $fallbacks);
    }

    /**
     * C2-W-124: whether the loss of `$node` is that of its breaks and pairs, and not its own.
     */
    private function losesContent(Paragraph $node): bool
    {
        if ($this->read->hasAny($node, ['caption', 'attrs', 'data', 'segments', 'metadata', 'dir', 'lang', 'role'])) {
            return false;
        }
        $texts = array_filter($node->children, static fn (InlineContent $child): bool => $child instanceof Text);
        foreach ($texts as $text) {
            if (trim($text->value, " \t") !== '') {
                return false;
            }
        }

        return count($texts) < count($node->children);
    }

    /**
     * A copy of `$node` in which `$change` replaced nodes below it, null where it replaced none.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, string): (\MarkupCarve\Carve\Ast\Node|null) $change
     * @param bool $spelledOnly Whether to leave out the fields that are not written where the node stands.
     */
    private function changed(Node $node, string $path, Closure $change, bool $spelledOnly = true): ?Node
    {
        return $change($node, $path) ?? $this->changedBelow($node, $path, $change, $spelledOnly);
    }

    /**
     * `changed()` without a change of `$node` itself.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, string): (\MarkupCarve\Carve\Ast\Node|null) $change
     * @param bool $spelledOnly
     */
    private function changedBelow(Node $node, string $path, Closure $change, bool $spelledOnly = true): ?Node
    {
        $changes = [];
        foreach ($spelledOnly ? $this->writtenFields($node) : $this->read->fieldValues($node) as $field => $value) {
            $isList = !$value instanceof Node;
            $children = $isList ? $value : [$value];
            $changed = [];
            foreach ($children as $at => $child) {
                $below = $child instanceof Node
                    ? $this->changed($child, $path . '/' . $field . ($isList ? '/' . $at : ''), $change, $spelledOnly) : null;
                if ($below !== null) {
                    $changed[$at] = $below;
                }
            }
            if ($changed !== []) {
                // One copy of the list, not one for each changed child.
                $changes[$field] = $isList ? array_replace($children, $changed) : $changed[0];
            }
        }

        return $changes === [] ? null : $this->read->with($node, $changes);
    }

    /**
     * The fields of `$node` that are written in its place. A cell holds text, and a source stands for its fallback.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>
     */
    private function writtenFields(Node $node): array
    {
        if ($node instanceof Table || $node instanceof CitationGroup) {
            return [];
        }
        $fields = $this->read->fieldValues($node);
        if ($node instanceof BlockExtension || ($node instanceof InlineExtension && !$this->read->spellsExtension($node))) {
            return $node->source !== null ? [] : array_intersect_key($fields, ['fallback' => true]);
        }
        if ($node instanceof IncludeNode) {
            return [];
        }
        unset($fields['extensions'], $fields['metadata'], $fields['longDescription'], $fields['short'], $fields['caption']);

        return $fields;
    }

    private function loss(Node $node, string $path): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('structure-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            'Carve source cannot spell a ' . $node->type()->value . ' node here',
            $path,
        );
    }
}

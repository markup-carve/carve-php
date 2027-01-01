<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use WeakMap;

/**
 * C2-W-117, C2-X-023: the nodes that no source holds wherever they stand: an extension without a source form, whose
 * fallback is written, small caps, whose content is written (C2-A-175), and a node that is written as
 * nothing. They leave the tree before the write, since one of them keeps the read-back from being compared with the tree.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class OmittedNodes
{
    /**
     * The nodes that an empty text behind them joins or keeps apart from what follows.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const JOINING = [
        NodeType::Comment,
        NodeType::Text,
        NodeType::NonBreakingSpace,
        NodeType::SmallCaps,
        NodeType::InlineExtension,
        NodeType::Code,
        NodeType::Math,
        NodeType::RawInline,
    ];

    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> The loss of each such node by path, null for an
     *   empty text beside another text, which is none.
     */
    private array $found = [];

    /**
     * Whether a nest of small caps can leave the tree at once. `LineBlockLosses` looks at the tree of each write, so a tree
     * with a line block takes one write for each level. Null until a nest asks.
     */
    private ?bool $treeTakesNests = null;

    private ?Document $tree = null;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, bool> What `isLasting()` gave. The walk asks again at each level around it.
     */
    private readonly WeakMap $lasting;

    private readonly State $slotLosses;

    private readonly FieldLossScan $slotFields;

    private readonly HeldExtensions $held;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param bool $opensSections Whether the content of a section takes its place (`SuppliedScan::hasUncheckedSection()`).
     */
    public function __construct(private readonly NodeRead $read, private readonly bool $opensSections = false)
    {
        $this->lasting = new WeakMap();
        $this->slotLosses = new State([], false, false);
        $this->slotFields = new FieldLossScan($this->slotLosses);
        $this->held = new HeldExtensions($read);
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null>
     */
    public function in(Document $tree): array
    {
        $this->found = [];
        $this->treeTakesNests = null;
        $this->tree = $tree;
        $this->node($tree, '');

        return $this->found;
    }

    /**
     * The losses of the write without these nodes, with those of the fields in their slots, which left the tree too.
     */
    public function withSlotLosses(Document $tree, WriteResult $written): WriteResult
    {
        $known = [];
        foreach ($written->diagnostics as $entry) {
            $known[$entry->code->value . ' ' . $entry->path] = true;
        }
        $losses = [];
        foreach ($this->slotLosses->losses as $entry) {
            $key = $entry->code->value . ' ' . $entry->path;
            if (!isset($known[$key])) {
                $known[$key] = true;
                $losses[] = $entry;
            }
        }

        return $losses === [] ? $written
            : new WriteResult($written->source, EntryOrder::sort($tree, [...$written->diagnostics, ...$losses]));
    }

    /**
     * The write reports a reference in the slots of such an extension, so one with a reference stays. One with
     * attributes whose fallback ends the last line stays too: the blank and the loss at that end are its own (carve#8461).
     */
    private function isWrittenAsFallback(Node $node, bool $isLast = false): bool
    {
        if ($node instanceof Section) {
            return $this->opensSections;
        }

        return ($node instanceof InlineExtension ? !$this->read->spellsExtension($node)
            : $node instanceof BlockExtension && $node->source === null)
            && (!$isLast || !$this->read->hasAny($node, UnhostedFields::TEXT_FIELDS) || !$this->endsLine($node->fallback))
            && ($node->slots === null || !$this->hasReportedReference($node));
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent>|null $fallback
     */
    private function endsLine(?array $fallback): bool
    {
        $last = $fallback === null ? null : end($fallback);

        return $last instanceof SoftBreak || ($last instanceof Comment && $last->form === CommentForm::Line);
    }

    /**
     * Whether the extension holds a reference, whose `href` may differ from its definition.
     */
    private function hasReportedReference(BlockExtension|InlineExtension $node): bool
    {
        foreach ((new NodeWalker($this->read->with($node, ['fallback' => []])))->all() as $at => $inner) {
            if ($at > 0 && $inner instanceof Link && $inner->key !== null) {
                return true;
            }
        }

        return false;
    }

    private function isNothing(Node $node): bool
    {
        if ($node instanceof InlineExtension || $node instanceof BlockExtension) {
            return $node->fallback === [] && $this->isWrittenAsFallback($node);
        }

        return $this->read->isOmittedPair($node)
            || ($this->read->writesNothing($node) && !$this->read->hasAny($node, UnhostedFields::TEXT_FIELDS));
    }

    private function node(Node $node, string $path): void
    {
        // Its source record is the whole spelling.
        if (($node instanceof InlineExtension || $node instanceof BlockExtension) && $node->source !== null) {
            return;
        }
        $fields = $this->read->fieldValues($node);
        unset($fields['extensions']);
        // An extension without a source is written as its fallback.
        if ($node instanceof IncludeNode || isset($fields['fallback'])) {
            unset($fields['children']);
        }
        foreach ($fields as $field => $value) {
            $below = $path . '/' . $field;
            if ($value instanceof Node) {
                $this->node($value, $below);
            } elseif ($field === 'children' && $this->isEmptyLeaf($node, $value)) {
                // The loss of the leaf covers what it holds, a heading's all but the extensions and a pair beside a blank.
                $holdsBlank = false;
                foreach ($value as $child) {
                    $holdsBlank = $holdsBlank || ($child instanceof Text && $child->value !== '');
                }
                foreach ($value as $at => $child) {
                    $isNamed = $holdsBlank && $child instanceof Node && $this->read->isOmittedPair($child);
                    $this->found[$below . '/' . $at] = $isNamed ? $this->loss($child, $below . '/' . $at) : null;
                }
                if ($node instanceof Heading) {
                    $this->held->lose($this->slotLosses, $node, $path);
                }
            } else {
                $inContent = $field === 'children';
                $this->nodes(
                    $value,
                    $below,
                    $inContent && ($this->keepsContent($value) || $this->spellsEmpty($node, $value)),
                    $inContent && LineEndBlanks::holdsLines($node->type()),
                );
            }
        }
    }

    /**
     * C2-W-116, C2-W-151: whether `$node` is a heading or a term that needs content, and `$nodes` write none but blanks.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<DecodedValue> $nodes
     */
    private function isEmptyLeaf(Node $node, array $nodes): bool
    {
        return ($node instanceof Heading || $node instanceof DefinitionTerm)
            && $this->writeNoContent($nodes) && !$this->holdOnlyBlanks($nodes);
    }

    /**
     * @param array<DecodedValue> $nodes
     */
    private function holdOnlyBlanks(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!$node instanceof SoftBreak && !$node instanceof Text) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<DecodedValue> $nodes
     */
    private function writeNoContent(array $nodes): bool
    {
        foreach ($nodes as $node) {
            $isEmpty = $node instanceof SoftBreak || ($node instanceof Text && $node->attrs === null && trim($node->value, " \t") === '')
                || ($node instanceof SmallCaps && $this->writeNoContent($node->children))
                || ($node instanceof InlineExtension && !$this->read->spellsExtension($node)
                    && $this->writeNoContent($this->read->writtenFallback($node)))
                || ($node instanceof Node && $this->read->isOmittedPair($node));
            if (!$isEmpty) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param string $path
     * @param bool $canOmit Whether the list may lose a node that is written as nothing.
     * @param bool $holdsLines Whether the end of the list ends a line.
     */
    private function nodes(array $nodes, string $path, bool $canOmit, bool $holdsLines = false): void
    {
        $joined = $canOmit ? $this->joinedTexts($nodes) : [];
        $last = array_key_last($nodes);
        $splicesContent = $this->holdsContent($nodes);
        $takesNests = null;
        foreach ($nodes as $at => $node) {
            // A text with a value is written, and holds no nodes.
            if ($node instanceof Text && $node->value !== '') {
                continue;
            }
            $below = $path . '/' . $at;
            if (is_array($node)) {
                $this->nodes($node, $below, false);
            } elseif ($node instanceof Node) {
                $omits = $this->isNothing($node)
                    ? $canOmit && (!$node instanceof Text || isset($joined[$at]) || $this->standsAlone($nodes, $at))
                    : ($node instanceof SmallCaps ? $splicesContent
                        : $this->isWrittenAsFallback($node, $holdsLines && $at === $last));
                if ($omits) {
                    $this->found[$below] = isset($joined[$at]) ? null : $this->loss($node, $below);
                    if ($node instanceof SmallCaps && $this->holdsNodes($node) && ($takesNests ??= $this->takesNests($nodes))) {
                        $this->nested($node, $below);
                    }
                    $this->below($node, $below);
                } elseif (!$this->read->isOmittedPair($node)) {
                    // The write of a pair without content reports what it holds.
                    $this->node($node, $below);
                }
            }
        }
    }

    /**
     * Looks for the losses in `$node`, which leaves the tree.
     */
    private function below(Node $node, string $path): void
    {
        if ($node instanceof Section) {
            $this->node($node, $path);
        } elseif (!$node instanceof Text && $this->isNothing($node)) {
            $this->held->lose($this->slotLosses, $node, $path);
        }
        if (($node instanceof BlockExtension || $node instanceof InlineExtension) && $node->slots !== null) {
            $this->slotFields->scanSlots($node, $path);
        }
    }

    /**
     * Whether the small caps in the small caps of `$nodes` can leave the tree at once: no level that is taken off can change
     * what the others lose.
     *
     * @param array<DecodedValue> $nodes
     */
    private function takesNests(array $nodes): bool
    {
        $this->treeTakesNests ??= $this->tree === null
            || !(new LineBlockLosses($this->read, new WriteResult('', [])))->holdsBlocks($this->tree);
        $behindCaps = false;

        return $this->treeTakesNests && !$this->dependsOnLevels($nodes, $behindCaps) && $this->holdsLastingContent($nodes);
    }

    private function holdsNodes(SmallCaps $caps): bool
    {
        foreach ($caps->children as $child) {
            if (!$child instanceof Text) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the small caps hold an extension that is written as its fallback, which depends on the end of its list, or an
     * empty text can come to stand behind small caps, where `joinedTexts()` looks at the small caps in front of it.
     *
     * @param array<DecodedValue> $nodes
     * @param bool $behindCaps
     */
    private function dependsOnLevels(array $nodes, bool &$behindCaps): bool
    {
        foreach ($nodes as $node) {
            if (
                ($node instanceof InlineExtension && !$this->read->spellsExtension($node))
                || ($behindCaps && $node instanceof Text && $node->value === '')
                || ($node instanceof SmallCaps && $this->dependsOnLevels($node->children, $behindCaps))
            ) {
                return true;
            }
            $behindCaps = $behindCaps || $node instanceof SmallCaps;
        }

        return false;
    }

    /**
     * Whether the list holds a node that no later write can take out: a text with more than blanks, also within pairs and
     * small caps, or another node without content of its own.
     *
     * @param array<DecodedValue> $nodes
     */
    private function holdsLastingContent(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node && ($this->lasting[$node] ??= $this->isLasting($node))) {
                return true;
            }
        }

        return false;
    }

    private function isLasting(Node $node): bool
    {
        if ($node instanceof Text) {
            return trim($node->value) !== '';
        }
        if (
            $node instanceof SoftBreak || $node instanceof HardBreak || $node instanceof InlineExtension
            || $node instanceof Comment || $this->isNothing($node)
        ) {
            return false;
        }
        $children = $this->read->fieldValues($node)['children'] ?? null;

        return $children === null || (is_array($children) && $this->holdsLastingContent($children));
    }

    /**
     * The nodes in the content of `$caps`, which stands in the list around it once the caps are written. The small caps in it
     * leave the tree together with `$caps`, so a nest of them takes one write and not one for each level. What else leaves
     * that content depends on the nodes beside it, so the next write tells.
     */
    private function nested(SmallCaps $caps, string $path): void
    {
        foreach ($caps->children as $at => $child) {
            $below = $path . '/children/' . $at;
            if ($child instanceof SmallCaps) {
                $this->found[$below] = $this->loss($child, $below);
                $this->nested($child, $below);
            } elseif (
                $child instanceof Node && !$child instanceof Text && !$child instanceof InlineExtension
                && !$this->isNothing($child)
            ) {
                $this->node($child, $below);
            }
        }
    }

    /**
     * C2-A-040: the empty texts of a run that holds other text, which are no loss, since they are read back as part of it.
     * One that stands alone is a loss, and the write reports one with `metadata`. The text at the edge
     * of small caps joins the run (C2-A-175).
     *
     * @param array<DecodedValue> $nodes
     *
     * @return array<int|string, true>
     */
    private function joinedTexts(array $nodes): array
    {
        $joined = [];
        $run = [];
        $holdsText = false;
        foreach ([...$nodes, null] as $at => $node) {
            if ($node instanceof Text) {
                $holdsText = $holdsText || $node->value !== '';
                if ($node->value === '' && $node->metadata === null) {
                    $run[$at] = true;
                }

                continue;
            }
            $caps = $node instanceof SmallCaps ? $this->read->childList($node) : [];
            $joined += $holdsText || $this->startsWithText($caps) ? $run : [];
            $run = [];
            $holdsText = $this->startsWithText(array_reverse($caps));
        }

        return $joined;
    }

    /**
     * Whether the empty text at `$at` leaves the tree as a loss of its own: it stands between two breaks, or it is the last
     * node, where it would hide how the nodes in front of it read back. A node that it can join or keep apart needs it.
     *
     * @param array<DecodedValue> $nodes
     * @param string|int $at
     */
    private function standsAlone(array $nodes, string|int $at): bool
    {
        $text = $nodes[$at];
        $before = $nodes[(int)$at - 1] ?? null;
        $behind = $nodes[(int)$at + 1] ?? null;
        if (!$text instanceof Text || $text->metadata !== null || !$before instanceof Node) {
            return false;
        }
        if ($behind !== null) {
            return $behind instanceof Node && $this->isBreak($before) && $this->isBreak($behind);
        }

        return !$this->isBreak($before) && !in_array($before->type(), self::JOINING, true);
    }

    private function isBreak(Node $node): bool
    {
        return $node instanceof SoftBreak || $node instanceof HardBreak;
    }

    /**
     * Whether the first node that is written as something is text. Small caps are written as their content (C2-A-175).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function startsWithText(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Text) {
                return $node instanceof SmallCaps && $this->startsWithText($this->read->childList($node));
            }
            if ($node->value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the list holds a node that is written as something. An emptied parent would be another loss. A list of
     * blanks and pairs keeps its blanks, which are the loss of a leaf (C2-W-151).
     *
     * @param array<DecodedValue> $nodes
     */
    private function keepsContent(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node && !$this->isNothing($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$node` writes its brackets around no content, so that the write without the pairs in it tells whether it
     * reads back. An empty text is its loss (C2-W-117), so one that holds a text keeps its content.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<DecodedValue> $nodes
     */
    private function spellsEmpty(Node $node, array $nodes): bool
    {
        return ($node instanceof Link || $node instanceof Span || $node instanceof InlineFootnote)
            && array_filter($nodes, static fn (mixed $child): bool => $child instanceof Text) === [];
    }

    /**
     * Whether the list holds a node that is written as something, breaks and blanks aside, also within small caps.
     *
     * @param array<DecodedValue> $nodes
     */
    private function holdsContent(array $nodes): bool
    {
        foreach ($nodes as $node) {
            $holds = match (true) {
                $node instanceof Text => trim($node->value) !== '',
                $node instanceof SmallCaps => $this->holdsContent($this->read->childList($node)),
                default => $node instanceof Node && !$node instanceof SoftBreak && !$node instanceof HardBreak && !$this->isNothing($node),
            };
            if ($holds) {
                return true;
            }
        }

        return false;
    }

    private function loss(Node $node, string $path): Diagnostic
    {
        $type = $node->type()->value;

        return new Diagnostic(
            new RecordCode('structure-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            "Carve source cannot spell a $type node here",
            $path,
        );
    }
}

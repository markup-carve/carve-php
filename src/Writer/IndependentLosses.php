<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-117, C2-W-124: names each value that no source holds at its own place, also where another loss beside it keeps
 * the read-back from being compared there. Such a value is a math or literal span over a blank line, or a text with U+0000
 * (C2-B-218). A second write without these values gives the losses that do not follow from them.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class IndependentLosses
{
    /**
     * The slots with no place in the source.
     *
     * @var array<string, true>
     */
    private const UNWRITTEN = ['longDescription' => true, 'metadata' => true, 'short' => true];

    /**
     * The math and literal spans over a blank line by path.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private array $spans = [];

    /**
     * The paths of the texts with U+0000.
     *
     * @var array<string, true>
     */
    private array $texts = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written The write of `$tree`.
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document): \MarkupCarve\Carve\Writer\WriteResult $write
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Node\Document $parse Reads a source with positions.
     */
    public function with(Document $tree, WriteResult $written, Closure $write, Closure $parse): WriteResult
    {
        if ($written->diagnostics === []) {
            return $written;
        }
        $spelled = $this->node($tree, '');
        if (!$spelled instanceof Document) {
            return $written;
        }
        $found = $this->structural($written->diagnostics);
        if (isset($found['']) && count($written->diagnostics) === 1) {
            return $written;
        }
        $kept = $written->diagnostics;
        $control = $found === [] ? null : $write($spelled);
        $source = null;
        if ($control !== null) {
            $source = $parse($written->source);
            $kept = $this->withTakenBlocks($tree, $kept, $control, $this->compared($tree, $written, $source, $control, $parse));
        }
        // Without a structural loss each span has its own report already.
        $spans = $found === [] ? [] : $this->spans;
        $kept = $this->uncovered($kept, array_map($this->lostNode(...), array_keys($spans), $spans));
        $kept = $this->uncovered($kept, $this->unheld($tree, $control === null ? [] : $control->diagnostics, $source));
        $kept = $this->uncovered($kept, array_map($this->lostText(...), array_keys($this->texts)));

        array_push($kept, ...$this->marksInLines($tree, $kept));

        return new WriteResult($written->source, EntryOrder::sort($tree, $kept));
    }

    /**
     * C2-A-069: the losses that `$kept` lacks of the marks around the spans in a line block, whose two ends stand in different
     * lines. A line block in a caption or a cell is written as its text.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $kept
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function marksInLines(Document $tree, array $kept): array
    {
        $named = $this->structural($kept);
        $losses = [];
        foreach (array_keys($this->spans) as $path) {
            // CC-8310: math is reported alone.
            if ($this->nodeAt($tree, $path) instanceof Math) {
                continue;
            }
            $marks = [];
            $isInLine = false;
            while (($path = substr($path, 0, (int)strrpos($path, '/'))) !== '') {
                $node = $this->nodeAt($tree, $path);
                if ($node instanceof Caption || $node instanceof TableCell) {
                    $isInLine = false;

                    break;
                }
                $isInLine = $isInLine || $node instanceof Line;
                if (!$isInLine && $node instanceof InlineContent && !$node instanceof SmallCaps && !$node instanceof Ruby) {
                    $marks[$path] = $node;
                }
            }
            $found = $isInLine ? array_diff_key($marks, $named, $losses) : [];
            $losses += array_combine(array_keys($found), array_map($this->lostNode(...), array_keys($found), $found));
        }

        return array_values($losses);
    }

    /**
     * The blocks that `$source`, the read-back of `$written`, holds. A write with other lines tells nothing.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param \MarkupCarve\Carve\Ast\Node\Document $source
     * @param \MarkupCarve\Carve\Writer\WriteResult $control The write without the values that no source holds.
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Node\Document $parse
     */
    private function compared(Document $tree, WriteResult $written, Document $source, WriteResult $control, Closure $parse): TakenBlocks
    {
        $added = [];
        foreach ($this->spans as $path => $span) {
            $added[$path] = $this->isOnOneLine($tree, $path) ? 0 : substr_count($this->read->value($span), "\n");
        }
        $joined = $added;
        foreach ($written->diagnostics as $entry) {
            // A span whose value is lost can be written on one line.
            $path = (string)preg_replace('~/value$~D', '', (string)$entry->path);
            if (isset($joined[$path]) && $path !== $entry->path) {
                $joined[$path] = 0;
            }
        }
        $all = substr_count($written->source, "\n") - substr_count($control->source, "\n");
        $lines = $this->addedLines($added);
        if ($lines[''] !== $all) {
            $lines = $this->addedLines($joined);
        }
        $blocks = new TakenBlocks($this->read, $lines, $this->structural($control->diagnostics));
        if ($lines[''] === $all) {
            $blocks->compare($tree, $source, $parse($control->source));
        }

        return $blocks;
    }

    /**
     * The lines that `$spans` add to each node above one of them, by path.
     *
     * @param array<string, int> $spans The lines that each adds, by path.
     *
     * @return array<string, int>
     */
    private function addedLines(array $spans): array
    {
        $lines = ['' => 0];
        foreach ($spans as $path => $added) {
            while ($path !== '') {
                $path = substr($path, 0, (int)strrpos($path, '/'));
                $lines[$path] = ($lines[$path] ?? 0) + $added;
            }
        }

        return $lines;
    }

    /**
     * `$entries` with the highest nodes that a span takes in. Below such a node the texts with a line feed and the fields
     * that `$control` loses are named too. A block that reads back has the losses it has in `$control`, and a node above
     * a span is not lost for the span.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param \MarkupCarve\Carve\Writer\WriteResult $control
     * @param \MarkupCarve\Carve\Writer\TakenBlocks $blocks
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function withTakenBlocks(Document $tree, array $entries, WriteResult $control, TakenBlocks $blocks): array
    {
        $alone = [];
        foreach ($control->diagnostics as $entry) {
            $alone[(string)$entry->path] = true;
        }
        $spans = $this->above(array_keys($this->spans));
        $kept = array_filter($entries, static function (Diagnostic $entry) use ($alone, $spans, $blocks): bool {
            $path = (string)$entry->path;
            $structural = $entry->code->value === 'structure-unspellable';
            if (!$structural && $entry->code->value !== 'field-unspellable') {
                return true;
            }

            return !$blocks->isTaken($path)
                && (isset($alone[$path]) || !($structural && isset($spans[$path])) && !$blocks->isHeld($path));
        });
        $added = [];
        foreach ($blocks->taken() as $path => $node) {
            $added[] = [$this->lostNode($path, $node), ...$this->lineFeedLosses($node, $path)];
        }
        // A field that a lost node cannot spell is lost for a reason of its own, but a text goes with its block.
        $added[] = array_filter($control->diagnostics, fn (Diagnostic $entry): bool => $entry->code->value === 'field-unspellable'
            && $blocks->isTaken((string)$entry->path) && !$this->isTextValue($tree, (string)$entry->path));

        return $this->uncovered($kept, array_merge(...$added), true);
    }

    private function isTextValue(Document $tree, string $path): bool
    {
        return str_ends_with($path, '/value') && $this->nodeAt($tree, substr($path, 0, -strlen('/value'))) instanceof Text;
    }

    /**
     * Whether the source of the node at `$path` has no line of its own: in a title, a table cell or an unwritten caption.
     */
    private function isOnOneLine(Document $tree, string $path): bool
    {
        if (str_contains($path, '/title/') || str_contains($path, '/short/')) {
            return true;
        }
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if ($this->nodeAt($tree, $at) instanceof TableCell) {
                return true;
            }
        }

        return false;
    }

    /**
     * The losses of the values in `$node`, which is lost, that hold a line feed.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function lineFeedLosses(Node $node, string $path): array
    {
        if ($node instanceof Text) {
            return str_contains($node->value, "\n") ? [$this->lostText($path)] : [];
        }
        $losses = [];
        foreach (array_diff_key($this->read->fieldValues($node), self::UNWRITTEN) as $field => $value) {
            if ($node instanceof CitationGroup || ($node instanceof IncludeNode && $field !== 'caption')) {
                continue;
            }
            foreach ($value instanceof Node ? ['' => $value] : $value as $at => $child) {
                if ($child instanceof Node) {
                    $losses[] = $this->lineFeedLosses($child, $path . '/' . $field . ($at === '' ? '' : '/' . $at));
                }
            }
        }

        return array_merge(...$losses);
    }

    /**
     * `$node` with the values that no source holds replaced, or null where it has none.
     */
    private function node(Node $node, string $path): ?Node
    {
        if ($node instanceof Text) {
            if (!str_contains($node->value, "\0")) {
                return null;
            }
            $this->texts[$path] = true;

            return $this->read->withValue($node, str_replace("\0", "\u{FFFD}", $node->value));
        }
        if ($node instanceof LiteralInline || $node instanceof Math) {
            if (preg_match('/\n[ \t]*\r?\n/', $node->value) !== 1) {
                return null;
            }
            $this->spans[$path] = $node;

            return $this->read->withValue($node, 'x');
        }
        // These write their source.
        if ($node instanceof BlockExtension || $node instanceof InlineExtension || $node instanceof IncludeNode) {
            return null;
        }
        $changes = [];
        foreach ($this->read->fieldValues($node) as $field => $value) {
            if ($field === 'metadata') {
                continue;
            }
            $at = $path . '/' . $field;
            $changed = $value instanceof Node ? $this->node($value, $at) : $this->nodes($value, $at);
            if ($changed !== null) {
                $changes[$field] = $changed;
            }
        }

        return $changes === [] ? null : $this->read->with($node, $changes);
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param string $path
     *
     * @return array<DecodedValue>|null
     */
    private function nodes(array $nodes, string $path): ?array
    {
        $changed = false;
        foreach ($nodes as $at => $node) {
            $other = $node instanceof Node ? $this->node($node, $path . '/' . $at) : null;
            if ($other !== null) {
                $nodes[$at] = $other;
                $changed = true;
            }
        }

        return $changed ? $nodes : null;
    }

    private function nodeAt(Node $root, string $path): ?Node
    {
        $node = $root;
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $node = $node === null ? null : $this->read->step($node, $step);
        }

        return $node instanceof Node ? $node : null;
    }

    /**
     * A block of blocks is not compared, since each level would hash the ones below it.
     */
    private function isCompared(Node $node): bool
    {
        return $this->isTextBlock($node) || in_array($node->type(), NodeType::INLINE, true);
    }

    private function isTextBlock(Node $node): bool
    {
        return $node instanceof Table || $node instanceof Paragraph || $node instanceof Heading;
    }

    /**
     * The entries of `$alone` whose node the source does not hold. Other content in the place of a span can change
     * what its neighbors need.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $alone
     * @param \MarkupCarve\Carve\Ast\Node|null $source The read-back of the source.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function unheld(Document $tree, array $alone, ?Node $source): array
    {
        if ($source === null) {
            return [];
        }
        $nodes = [];
        foreach ($alone as $entry) {
            $path = (string)$entry->path;
            $node = null;
            for ($at = $path; $node === null && $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $node = $this->nodeAt($tree, $at);
            }
            if ($node !== null && $this->isCompared($node)) {
                $nodes[$path] = $node;
            }
        }
        $held = array_diff_key($nodes, (new SurvivingNodes($this->read, $source))->missing($tree, $nodes));

        return array_filter($alone, static fn (Diagnostic $entry): bool => !isset($held[(string)$entry->path]));
    }

    /**
     * `$kept` with the entries of `$added` that none of it names, holds or stands below.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $kept
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $added
     * @param bool $besideValues Whether an entry that stands below one of `$added` leaves it in.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function uncovered(array $kept, array $added, bool $besideValues = false): array
    {
        $paths = array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $kept);
        $named = array_fill_keys($paths, true) + ($besideValues ? [] : $this->above($paths));
        $wrappers = $this->structural($kept);
        foreach ($added as $entry) {
            $path = (string)$entry->path;
            if (!isset($named[$path]) && array_intersect_key($this->above([$path]), $wrappers) === []) {
                $kept[] = $entry;
            }
        }

        return $kept;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string, true>
     */
    private function structural(array $entries): array
    {
        $paths = [];
        foreach ($entries as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $paths[(string)$entry->path] = true;
            }
        }

        return $paths;
    }

    /**
     * The paths that one of `$paths` stands below.
     *
     * @param array<string> $paths
     *
     * @return array<string, true>
     */
    private function above(array $paths): array
    {
        $above = [];
        foreach ($paths as $path) {
            while ($path !== '') {
                $path = substr($path, 0, (int)strrpos($path, '/'));
                if (isset($above[$path])) {
                    break;
                }
                $above[$path] = true;
            }
        }

        return $above;
    }

    private function lostNode(string $path, Node $node): Diagnostic
    {
        return $this->entry('structure-unspellable', 'a ' . Kinds::name($node) . ' node here', $path);
    }

    private function lostText(string $path): Diagnostic
    {
        return $this->entry('field-unspellable', 'the value field of a text node here', $path . '/value');
    }

    private function entry(string $code, string $what, string $path): Diagnostic
    {
        return new Diagnostic(new RecordCode($code), Severity::Warning, Channel::RenderLoss, "Carve source cannot spell $what", $path);
    }
}

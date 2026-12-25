<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-117, C2-W-124: names each value that no source holds at its own place, also where another loss beside it keeps
 * the read-back from being compared there. Such a value is a verbatim span over a blank line, or a text with U+0000
 * (C2-B-218). A second write without these values gives the losses that do not follow from them.
 *
 * @internal
 */
final class IndependentLosses
{
    /**
     * The verbatim spans over a blank line by path.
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
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Node $parse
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
        $alone = $found === [] ? [] : $write($spelled)->diagnostics;
        $lostAlone = $this->structural($alone);
        $above = $this->above([...array_keys($this->spans)]);
        $follows = [];
        $blocks = [];
        foreach (array_diff_key($found, $lostAlone) as $path => $_) {
            $node = $this->nodeAt($spelled, $path);
            // A mark around such a span is lost with it, since the blank line ends its paragraph.
            if ($node !== null && !in_array($node->type(), NodeType::INLINE, true)) {
                $follows[$path] = true;
                $blocks += $this->blocks($node, $path);
            }
        }
        $gone = $this->gone($spelled, array_diff_key($blocks, $above), $parse($written->source));
        $kept = array_filter($written->diagnostics, static function (Diagnostic $entry) use ($follows, $above, $blocks, $gone): bool {
            $path = (string)$entry->path;

            return $entry->code->value !== 'structure-unspellable' || !isset($follows[$path])
                || !isset($above[$path]) && (!isset($blocks[$path]) || isset($gone[$path]));
        });
        // A span can take the blocks behind it in. Such a block is lost beside each changed value in it.
        $kept = $this->uncovered($kept, array_map($this->lostNode(...), array_keys($gone), $gone), true);
        // Without a structural loss each span has its own report already.
        $spans = $found === [] ? [] : $this->spans;
        $kept = $this->uncovered($kept, array_map($this->lostNode(...), array_keys($spans), $spans));
        $kept = $this->uncovered($kept, $alone);
        $kept = $this->uncovered($kept, array_map($this->lostText(...), array_keys($this->texts)));

        return new WriteResult($written->source, EntryOrder::sort($tree, $kept));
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
        if ($node instanceof Code || $node instanceof LiteralInline || $node instanceof Math) {
            if (preg_match('/\n[ \t]*\r?\n/', $node->value) !== 1) {
                return null;
            }
            $this->spans[$path] = $node;

            return $this->read->withValue($node, 'x');
        }
        // These write their source, and a line of a line block has rules of its own (C2-A-069).
        if ($node instanceof BlockExtension || $node instanceof InlineExtension || $node instanceof IncludeNode || $node instanceof Line) {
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
     * @param array<\MarkupCarve\Carve\Ast\Node|mixed> $nodes
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|mixed>|null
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
     * The blocks from `$node` down that hold no other block that is compared.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node> By path.
     */
    private function blocks(Node $node, string $path): array
    {
        if ($this->isCompared($node)) {
            return [$path => $node];
        }
        $blocks = [];
        foreach ($this->read->childList($node) as $at => $child) {
            $blocks += $this->blocks($child, $path . '/children/' . $at);
        }

        return $blocks;
    }

    private function isCompared(Node $node): bool
    {
        return $node instanceof Table || $node instanceof Paragraph || $node instanceof Heading;
    }

    /**
     * Those of `$blocks` that the source gives less often than the tree holds them.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param \MarkupCarve\Carve\Ast\Node $readback
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function gone(Document $tree, array $blocks, Node $readback): array
    {
        if ($blocks === []) {
            return [];
        }
        $keys = array_map($this->key(...), $blocks);
        $missing = array_fill_keys($keys, 0);
        $this->count($tree, 1, $missing);
        $this->count($readback, -1, $missing);

        return array_filter($blocks, static fn (string $path): bool => $missing[$keys[$path]] > 0, ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param int $by
     * @param array<string, int> $missing
     */
    private function count(Node $root, int $by, array &$missing): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($this->isCompared($node)) {
                $key = $this->key($node);
                if (isset($missing[$key])) {
                    $missing[$key] += $by;
                }
            }
            foreach ($this->read->fieldValues($node) as $value) {
                array_push($pending, ...array_filter(
                    $value instanceof Node ? [$value] : $value,
                    static fn (mixed $each): bool => $each instanceof Node,
                ));
            }
        }
    }

    /**
     * What the block reads back as: its kind and the values below it, a CR LF as a line feed.
     */
    private function key(Node $node): string
    {
        $value = str_replace("\r\n", "\n", $this->read->string($node, 'value') ?? '');
        $key = Kinds::name($node) . strlen($value) . ':' . $value;
        foreach ($this->read->childList($node) as $child) {
            $key .= '(' . $this->key($child) . ')';
        }

        return $key;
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

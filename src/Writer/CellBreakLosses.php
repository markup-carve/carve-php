<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-I-102, C2-W-117: a row of a pipe table without continuation rows is one line, so no break of its cells reads back but
 * a hard break at the end. The rounds name only the first difference of a cell.
 *
 * @internal
 */
final class CellBreakLosses
{
    /**
     * @var array<string, true>
     */
    private array $lost = [];

    /**
     * @var list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $found = [];

    public function __construct(private readonly NodeRead $read, private readonly WriteResult $written)
    {
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
    }

    public function with(Node $tree, Node $readback): WriteResult
    {
        $this->blocks($tree, $readback, '');

        return $this->found === [] ? $this->written
            : new WriteResult($this->written->source, [...$this->written->diagnostics, ...$this->found]);
    }

    /**
     * The path of the hard break at the end of `$nodes`, which reads back, also of the small caps there, which are written as their
     * content (C2-A-175).
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path The path of the list.
     */
    public static function kept(NodeRead $read, array $nodes, string $path): ?string
    {
        $last = array_pop($nodes);
        while ($last instanceof SoftBreak || ($last instanceof Text && $last->value === '')) {
            $last = array_pop($nodes);
        }
        if ($last instanceof SmallCaps) {
            return self::kept($read, $read->childList($last), $path . '/' . count($nodes) . '/children');
        }

        return $last instanceof HardBreak ? $path . '/' . count($nodes) : null;
    }

    /**
     * Where a block is missing in the read-back, the places behind it are not those of the tree.
     */
    private function blocks(Node $node, Node $other, string $path): void
    {
        if ($node->type() !== $other->type() || isset($this->lost[$path])) {
            return;
        }
        if ($node instanceof TableCell) {
            $this->cell($node, $other, $path);

            return;
        }
        $children = $this->read->childList($node);
        $read = $this->read->childList($other);
        if (count($children) !== count($read)) {
            return;
        }
        foreach ($children as $at => $child) {
            if ($node instanceof Table || $this->read->childList($child) !== []) {
                $this->blocks($child, $read[$at], $path . '/children/' . $at);
            }
        }
    }

    private function cell(TableCell $cell, Node $other, string $path): void
    {
        $block = $this->read->childList($cell)[0] ?? null;
        $read = $this->read->childList($other)[0] ?? null;
        if ($block === null || $read === null) {
            return;
        }
        $kept = self::kept($this->read, $this->read->childList($read), '/children');
        if ($this->breaks($read, '', $kept) !== []) {
            return;
        }
        $kept = self::kept($this->read, $this->read->childList($block), $path . '/children/0/children');
        foreach ($this->breaks($block, $path . '/children/0', $kept) as $at => $kind) {
            if (!isset($this->lost[$at])) {
                $this->found[] = new Diagnostic(
                    new RecordCode('structure-unspellable'),
                    Severity::Warning,
                    Channel::RenderLoss,
                    "Carve source cannot spell a $kind node here",
                    $at,
                );
            }
        }
    }

    /**
     * @return array<string, string> The kinds of the breaks below `$node` other than the one at `$kept`, by path.
     */
    private function breaks(Node $node, string $path, ?string $kept): array
    {
        $found = [];
        $pending = [[$node, $path]];
        while (($entry = array_pop($pending)) !== null) {
            [$node, $path] = $entry;
            if (($node instanceof SoftBreak || $node instanceof HardBreak) && $path !== $kept) {
                $found[$path] = Kinds::name($node);
            }
            // A lost extension is written as its fallback, whose losses the write of the fallback names.
            foreach ($node instanceof InlineExtension ? [] : $this->read->childList($node) as $at => $child) {
                $pending[] = [$child, $path . '/children/' . $at];
            }
        }

        return $found;
    }
}

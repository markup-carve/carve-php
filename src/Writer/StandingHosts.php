<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-124: takes out the report of a block that can have a caption, or of its `caption` field, where the block reads back
 * with no loss but those that other reports name. The comparison with the read-back reports the whole block beside another
 * lost one, before the later passes name what its caption loses.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class StandingHosts
{
    /**
     * @var string
     */
    private const FIELD = '/caption';

    /**
     * A text that writes nothing.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\NodeType|string>
     */
    private const EMPTY_TEXT = ['type' => NodeType::Text, 'value' => ''];

    private readonly ReadonlyInput $arrays;

    /**
     * @var array<string, bool> The reported paths, true for a lost node.
     */
    private array $lost = [];

    public function __construct(private readonly NodeRead $read)
    {
        $this->arrays = new ReadonlyInput(kinds: true, positions: false, nodeIds: false);
    }

    /**
     * `$spelled`, the write of `$tree`, without the reports of blocks that stand in its source.
     */
    public function settled(Document $tree, ReadWrite $spelled): WriteResult
    {
        $written = $spelled->result;
        $reported = $this->reportedHosts($tree, $written);
        if ($reported === []) {
            return $written;
        }
        $source = $spelled->source();
        $places = (new CaptionPlaces($this->read))->in($tree);
        $standing = [];
        foreach ((new CaptionPlaces($this->read))->in($source) as $type => $hosts) {
            // The blocks of a type are matched by their number.
            if (count($hosts) !== count($places[$type] ?? [])) {
                continue;
            }
            foreach ($places[$type] as $at => $place) {
                $isField = $reported[$place->path] ?? null;
                if ($isField !== null && $this->isStanding($tree, $place, $source, $hosts[$at], $isField)) {
                    $standing[$isField ? $place->path . self::FIELD : $place->path] = true;
                }
            }
        }

        $kept = array_values(array_filter(
            $written->diagnostics,
            static fn (Diagnostic $entry): bool => !isset($standing[(string)$entry->path]),
        ));

        // The last report of a write says that it lost something.
        return $standing === [] || $kept === [] ? $written : new WriteResult($written->source, $kept);
    }

    /**
     * The reported blocks that can have a caption, by path: true where only their `caption` field is reported.
     *
     * @return array<string, bool>
     */
    private function reportedHosts(Document $tree, WriteResult $written): array
    {
        $this->lost = [];
        $hosts = [];
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            $isNode = $entry->code->value === 'structure-unspellable';
            $this->lost[$path] = ($this->lost[$path] ?? false) || $isNode;
            if (!$isNode && str_ends_with($path, self::FIELD)) {
                $hosts[substr($path, 0, -strlen(self::FIELD))] ??= true;
            } elseif ($isNode && $this->canStand($this->read->at($tree, $path))) {
                $hosts[$path] = false;
            }
        }

        return $hosts;
    }

    private function canStand(?Node $node): bool
    {
        return $node instanceof Table || $node instanceof CodeBlock || $this->read->node($node, 'caption') !== null;
    }

    /**
     * Whether the block at `$place` stands in the source as `$read`: in the same blocks, and without a loss that no report in
     * it names.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\CaptionPlace $place
     * @param \MarkupCarve\Carve\Ast\Node\Document $source
     * @param \MarkupCarve\Carve\Writer\CaptionPlace $read
     * @param bool $isField Whether only its caption is compared.
     */
    private function isStanding(Document $tree, CaptionPlace $place, Document $source, CaptionPlace $read, bool $isField): bool
    {
        if ($this->holders($tree, $place->path, $this->lost) !== $this->holders($source, $read->path, [])) {
            return false;
        }
        [$node, $other, $path] = $isField ? [$place->caption, $read->caption, $place->path . self::FIELD]
            : [$place->host, $read->host, $place->path];
        if ($node === null || $other === null) {
            return false;
        }
        $removed = [];
        $trimmed = LineEndBlanks::below($node, $path, $removed);
        // The reports have the paths of the supplied nodes.
        $node = $removed === [] ? $trimmed : $node;
        [$left, $right] = $this->unnamed($this->arrays->subtree($node), $this->arrays->subtree($other), $path);

        return TreeEquality::equal($left, $right);
    }

    /**
     * The kinds of the blocks around the one at `$path` that `$lost` does not hold.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param string $path
     * @param array<string, bool> $lost
     *
     * @return array<\MarkupCarve\Carve\Ast\NodeType|null>
     */
    private function holders(Document $tree, string $path, array $lost): array
    {
        $kinds = [];
        $node = $tree;
        $at = '';
        foreach (array_chunk(array_slice(explode('/', $path), 1), 2) as [$field, $index]) {
            if (!($lost[$at] ?? false)) {
                $kinds[] = $this->read->kind($node);
            }
            $at .= '/' . $field . '/' . $index;
            $node = $this->read->nodes($node, $field)[(int)$index] ?? null;
            if (!$node instanceof Node) {
                break;
            }
        }

        return $kinds;
    }

    /**
     * Two values without the nodes and fields below `$path` that a report names, and without empty texts. A named
     * field gets the value of `$node`.
     *
     * @param array<DecodedValue> $node The value at `$path` of the tree.
     * @param array<DecodedValue> $read What it reads back as.
     * @param string $path
     *
     * @return array{array<DecodedValue>, array<DecodedValue>}
     */
    private function unnamed(array $node, array $read, string $path): array
    {
        $isList = array_is_list($node);
        $kept = [];
        foreach ($node as $field => $value) {
            $here = $path . '/' . $field;
            $at = $isList ? count($kept) : $field;
            if ($this->lost[$here] ?? false) {
                if (!$isList) {
                    unset($read[$at]);
                }

                continue;
            }
            if ($isList && $value === self::EMPTY_TEXT) {
                continue;
            }
            if (isset($this->lost[$here])) {
                $read[$at] = $value;
            } elseif (is_array($value) && is_array($read[$at] ?? null)) {
                [$value, $read[$at]] = $this->unnamed($value, $read[$at], $here);
            }
            $kept[$at] = $value;
        }

        return [$kept, $read];
    }
}

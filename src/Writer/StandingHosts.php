<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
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
     * @var string
     */
    private const TEXT = 'text';

    private readonly ReadonlyInput $arrays;

    /**
     * @var array<string, bool> The reported paths, true for a lost node.
     */
    private array $lost = [];

    /**
     * @var array<string, array<int>> The indexes of the texts that trimming dropped, by the path of their list.
     */
    private array $removed = [];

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
        // The fallback of a lost extension stands in the source.
        $gone = array_fill_keys(array_keys($this->lost, true, true), true);
        $places = (new CaptionPlaces($this->read, $gone, true))->in($tree);
        $standing = [];
        foreach ((new CaptionPlaces($this->read, [], true))->in($source) as $type => $hosts) {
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
        return $node instanceof Table || $node instanceof CodeBlock || $node instanceof Paragraph || $node instanceof Heading
            || $this->read->node($node, 'caption') !== null;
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
        $this->removed = [];
        $node = LineEndBlanks::below($node, $path, $this->removed);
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
     * Two values without the nodes and fields below `$path` that a report names. A named field gets the value of
     * `$node`.
     *
     * @param array<DecodedValue> $node The value at `$path` of the tree.
     * @param array<DecodedValue> $read What it reads back as.
     * @param string $path
     *
     * @return array{array<DecodedValue>, array<DecodedValue>}
     */
    private function unnamed(array $node, array $read, string $path): array
    {
        if (array_is_list($node)) {
            return $this->unnamedItems($node, $read, $path);
        }
        $kept = [];
        foreach ($node as $field => $value) {
            $here = $path . '/' . $field;
            if ($this->lost[$here] ?? false) {
                unset($read[$field]);

                continue;
            }
            $kept[$field] = $value;
            $this->settle($kept, $read, $field, $here);
        }

        return [$kept, $read];
    }

    /**
     * `unnamed()` for a list, in which adjacent texts read back as one (C2-A-040).
     *
     * @param array<DecodedValue> $items
     * @param array<DecodedValue> $read
     * @param string $path
     *
     * @return array{array<DecodedValue>, array<DecodedValue>}
     */
    private function unnamedItems(array $items, array $read, string $path): array
    {
        $runs = [];
        $isBehindText = false;
        foreach ($this->suppliedPaths(count($items), $path) as $at => $here) {
            if ($this->lost[$here] ?? false) {
                continue;
            }
            $isText = Kinds::name($items[$at]) === self::TEXT;
            if ($isText && $isBehindText) {
                $runs[count($runs) - 1][$here] = $items[$at];
            } else {
                $runs[] = [$here => $items[$at]];
            }
            $isBehindText = $isText;
        }
        $read = array_is_list($read) ? TreeEquality::coalesced($read) : $read;
        $kept = [];
        foreach ($runs as $at => $run) {
            $here = (string)array_key_first($run);
            $value = $run[$here];
            if (count($run) > 1 && is_array($value)) {
                $value = ['value' => $this->joined($run)] + $value + $this->unnamedFields($run);
                $back = $read[$at] ?? null;
                if (is_array($back) && Kinds::name($back) === self::TEXT && $this->holdsUnnamed($run, $this->characters($back))) {
                    $read[$at] = ['value' => $value['value']] + $back;
                }
            }
            $kept[$at] = $value;
            $this->settle($kept, $read, $at, $here);
        }

        return [$kept, $read];
    }

    /**
     * Makes the value at `$at` of both the same where a report names it, and else takes out what a report below it names.
     *
     * @param array<DecodedValue> $kept
     * @param array<DecodedValue> $read
     * @param string|int $at
     * @param string $path The path of the value in the supplied tree.
     */
    private function settle(array &$kept, array &$read, string|int $at, string $path): void
    {
        $value = $kept[$at];
        $back = $read[$at] ?? null;
        if (isset($this->lost[$path])) {
            $read[$at] = $value;
        } elseif (is_array($value) && is_array($back)) {
            [$kept[$at], $read[$at]] = $this->unnamed($value, $back, $path);
        }
    }

    /**
     * The paths in the supplied tree of the `$count` items that trimming left in the list at `$path`.
     *
     * @return array<int, string>
     */
    private function suppliedPaths(int $count, string $path): array
    {
        $dropped = array_fill_keys($this->removed[$path] ?? [], true);
        $paths = [];
        for ($index = 0; $count > 0; $index++) {
            if (!isset($dropped[$index])) {
                $paths[] = $path . '/' . $index;
                $count--;
            }
        }

        return $paths;
    }

    /**
     * @param array<string, DecodedValue> $run
     */
    private function joined(array $run): string
    {
        $joined = '';
        foreach ($run as $text) {
            $joined .= is_array($text) ? $this->characters($text) : '';
        }

        return $joined;
    }

    /**
     * The fields of the texts of `$run` that no report names. Equality keeps only those of the first text, so a loss in
     * another one would go unseen.
     *
     * @param array<string, DecodedValue> $run
     *
     * @return array<string, DecodedValue>
     */
    private function unnamedFields(array $run): array
    {
        $fields = [];
        foreach ($run as $path => $text) {
            foreach (is_array($text) && !isset($this->lost[$path]) ? $text : [] as $field => $value) {
                if (!isset($this->lost[$path . '/' . $field])) {
                    $fields[(string)$field] = $value;
                }
            }
        }

        return $fields;
    }

    /**
     * @param array<DecodedValue> $text
     */
    private function characters(array $text): string
    {
        $value = $text['value'] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Whether `$read` holds the texts of `$run` in their order, with anything in the place of one that a report names.
     *
     * @param array<string, DecodedValue> $run The texts by path.
     * @param string $read
     */
    private function holdsUnnamed(array $run, string $read): bool
    {
        $parts = [''];
        foreach ($run as $path => $text) {
            if (isset($this->lost[$path]) || isset($this->lost[$path . '/value'])) {
                $parts[] = '';
            } elseif (is_array($text)) {
                $parts[count($parts) - 1] .= $this->characters($text);
            }
        }
        $first = array_shift($parts);
        $last = array_pop($parts);
        if ($last === null) {
            return $first === $read;
        }
        $end = strlen($read) - strlen($last);
        if (!str_starts_with($read, $first) || !str_ends_with($read, $last)) {
            return false;
        }
        $at = strlen($first);
        foreach ($parts as $part) {
            $found = strpos($read, $part, $at);
            if ($found === false) {
                return false;
            }
            $at = $found + strlen($part);
        }

        return $at <= $end;
    }
}

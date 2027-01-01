<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-117: a text that takes a backslash after its loss was found, or that stands in the block a lost break leaves behind
 * it, reads back with its value. Its report is taken out.
 *
 * @internal
 */
final class StandingTexts
{
    /**
     * @var string
     */
    private const VALUE = '/value';

    /**
     * @var array<string, true> The paths of the lost nodes.
     */
    private array $lost = [];

    /**
     * @var list<array{string, array<string>}> The content in reading order: its form, and the paths of its texts.
     */
    private array $items = [];

    /**
     * @var array<int, true> The supplied items whose text has a lost node behind it.
     */
    private array $open = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    public function settled(Document $tree, ReadWrite $spelled): WriteResult
    {
        $written = $spelled->result;
        $reported = [];
        foreach ($written->diagnostics as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
        $written = $this->withoutNamedValues($tree, $this->withoutRoot($tree, $spelled));
        foreach ($written->diagnostics as $at => $entry) {
            $path = (string)$entry->path;
            if (str_ends_with($path, self::VALUE)) {
                $node = $this->read->at($tree, substr($path, 0, -strlen(self::VALUE)));
                // What a CR becomes shows only in the source.
                if ($node instanceof Text && $node->value !== '' && !str_contains($node->value, "\r")) {
                    $reported[$at] = substr($path, 0, -strlen(self::VALUE));
                }
            }
        }
        if ($reported === [] || isset($this->lost[''])) {
            return $written;
        }
        $standing = $this->standing($this->itemsOf($tree), $this->itemsOf($spelled->source(), false));
        $kept = array_filter(
            $written->diagnostics,
            static fn (Diagnostic $entry, int $at): bool => !isset($reported[$at], $standing[$reported[$at]]),
            ARRAY_FILTER_USE_BOTH,
        );

        // The last report of a write says that it lost something.
        return $kept === [] ? $written : new WriteResult($written->source, $kept);
    }

    /**
     * C2-W-124: the document is no loss where each of its blocks reads back as its type, and where only content that has a
     * report of its own reads otherwise.
     */
    private function withoutRoot(Document $tree, ReadWrite $spelled): WriteResult
    {
        $written = $spelled->result;
        if (!isset($this->lost['']) || count($written->diagnostics) < 2) {
            return $written;
        }
        $read = $spelled->source();
        $types = array_map(Kinds::name(...), $tree->children);
        $supplied = $this->itemsOf($tree);
        $found = $this->itemsOf($read, false);
        if ($types !== array_map(Kinds::name(...), $read->children) || count($supplied) !== count($found)) {
            return $written;
        }
        $reported = [];
        foreach ($written->diagnostics as $entry) {
            $reported[(string)$entry->path] = true;
        }
        foreach ($supplied as $at => [$form, $paths]) {
            $isNamed = array_filter($paths, static fn (string $path): bool => isset($reported[$path . self::VALUE])) !== [];
            if ($form !== $found[$at][0] && !$isNamed) {
                return $written;
            }
        }
        unset($this->lost['']);

        return new WriteResult(
            $written->source,
            array_values(array_filter($written->diagnostics, static fn (Diagnostic $entry): bool => $entry->path !== '')),
        );
    }

    /**
     * C2-W-124: the loss of a node covers its own value and the empty texts below it. A loss below a block that has no
     * value field is the one that a report of that field stands for.
     */
    private function withoutNamedValues(Document $tree, WriteResult $written): WriteResult
    {
        $above = [];
        foreach (array_keys($this->lost) as $lost) {
            for ($at = (string)strrchr($lost, '/'); $at !== ''; $at = (string)strrchr($lost, '/')) {
                $lost = substr($lost, 0, -strlen($at));
                if (isset($above[$lost])) {
                    break;
                }
                $above[$lost] = true;
            }
        }
        $kept = array_values(array_filter($written->diagnostics, function (Diagnostic $entry) use ($tree, $above): bool {
            $path = (string)$entry->path;
            if (!str_ends_with($path, self::VALUE)) {
                return true;
            }
            $path = substr($path, 0, -strlen(self::VALUE));
            $node = $this->read->at($tree, $path);
            $isEmpty = $node instanceof Text && $node->value === '';
            if ($node !== null && isset($above[$path]) && !$this->read->has($node, 'value')) {
                return false;
            }
            if ($node instanceof Comment) {
                // A comment that another one takes still names the value that it had.
                return true;
            }
            for ($at = $path; $at !== ''; $at = $isEmpty ? substr($at, 0, (int)strrpos($at, '/')) : '') {
                if (isset($this->lost[$at])) {
                    return false;
                }
            }

            return true;
        }));

        return count($kept) === count($written->diagnostics) ? $written : new WriteResult($written->source, $kept);
    }

    /**
     * The texts in the equal items at the start and at the end of the two lists.
     *
     * @param list<array{string, array<string>}> $supplied
     * @param list<array{string, array<string>}> $read
     *
     * @return array<string, true>
     */
    private function standing(array $supplied, array $read): array
    {
        $paths = [];
        $shorter = min(count($supplied), count($read));
        for ($head = 0; $head < $shorter && $supplied[$head][0] === $read[$head][0]; $head++) {
            array_push($paths, ...$this->texts($supplied[$head]));
        }
        // C2-A-040: what a lost node is written as joins the text in front of it.
        if ($head < $shorter && isset($this->open[$head]) && str_starts_with($read[$head][0], $supplied[$head][0])) {
            array_push($paths, ...$this->texts($supplied[$head]));
        }
        $supplied = array_reverse(array_slice($supplied, $head));
        $read = array_reverse(array_slice($read, $head));
        for ($tail = 0; $tail < $shorter - $head && $supplied[$tail][0] === $read[$tail][0]; $tail++) {
            array_push($paths, ...$this->texts($supplied[$tail]));
        }

        return array_fill_keys($paths, true);
    }

    /**
     * The paths of an item. A text of blanks alone has none: it can be the blank that the value beside it lost.
     *
     * @param array{string, array<string>} $item
     *
     * @return array<string>
     */
    private function texts(array $item): array
    {
        return trim(strstr($item[0], "\0") ?: '', "\0 \t") === '' ? [] : $item[1];
    }

    /**
     * @return list<array{string, array<string>}>
     */
    private function itemsOf(Document $tree, bool $isSupplied = true): array
    {
        $this->items = [];
        $this->add($tree, '', '', $isSupplied);

        return $this->items;
    }

    private function add(Node $node, string $path, string $marks, bool $isSupplied): void
    {
        $isBehindText = false;
        foreach ($this->read->childList($node) as $at => $child) {
            $here = $path . '/children/' . $at;
            if ($isSupplied && isset($this->lost[$here])) {
                if ($isBehindText) {
                    $this->open[count($this->items) - 1] = true;
                }

                continue;
            }
            $name = Kinds::name($child);
            if ($child instanceof Text) {
                $last = count($this->items) - 1;
                if ($isBehindText) {
                    $this->items[$last][0] .= $child->value;
                    $this->items[$last][1][] = $here;
                } else {
                    $this->items[] = [$marks . "\0" . $child->value, [$here]];
                }
            } elseif ($this->read->childList($child) === []) {
                $this->items[] = [$marks . '/' . $name . "\0" . ($this->read->string($child, 'value') ?? ''), [$here]];
            } else {
                $this->add($child, $here, $child instanceof InlineContent ? $marks . '/' . $name : $marks, $isSupplied);
            }
            $isBehindText = $child instanceof Text;
        }
    }
}

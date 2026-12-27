<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-016, C2-W-022: a no-break space at a line end is written as U+00A0, and a carriage return behind it is not
 * written. Both are lost, so the tree takes the text that its line reads back as, and the repair rounds compare that
 * (carve-js `spellLineEnds`, write-trim.ts).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class LineEndSpaces
{
    /**
     * @var string
     */
    private const ONLY_CR = '/\A[ \t]*\r[ \t]*\z/';

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $kept = [];

    /**
     * @var array<string, array<int>> The indexes of the nodes that left their list, by its path.
     */
    private array $removed = [];

    /**
     * @var array<string, true>
     */
    private array $lost = [];

    /**
     * @var array<string, true> The values of the texts that stand for a space alone, whose loss that of the space covers.
     */
    private array $replaced = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses The losses of the tree as supplied.
     */
    public function __construct(private readonly NodeRead $read, private readonly array $losses)
    {
        foreach ($losses as $entry) {
            if ($entry->code->value === 'structure-unspellable') {
                $this->lost[(string)$entry->path] = true;
            }
        }
    }

    /**
     * The tree with each lost space as text, null where no line ends with one.
     */
    public function spelled(Document $tree): ?Document
    {
        if ($this->lost === []) {
            return null;
        }
        $spelled = $this->node($tree, '');

        return $this->kept !== [] && $spelled instanceof Document ? $spelled : null;
    }

    public function layout(?Layout $layout): ?Layout
    {
        return LineEndBlanks::remapLayout($layout, $this->removed);
    }

    /**
     * The losses of the spelled tree at their places in the supplied one, with those of the line ends.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(array $entries): array
    {
        $losses = $this->kept;
        foreach ($entries as $entry) {
            $path = $entry->path === null ? null : LineEndBlanks::suppliedPath($entry->path, $this->removed);
            if (isset($this->replaced[(string)$path])) {
                continue;
            }
            $losses[] = $path === $entry->path ? $entry
                : new Diagnostic(new RecordCode($entry->code->value), $entry->severity, $entry->channel, $entry->message, $path);
        }

        return $losses;
    }

    private function node(Node $node, string $path): Node
    {
        // A cell spells the space before its closing pipe.
        if ($node instanceof Text || $node instanceof Table) {
            return $node;
        }
        $changes = [];
        foreach ($this->read->fieldValues($node) as $field => $value) {
            $slot = $path . '/' . $field;
            $changed = $value instanceof Node
                ? $this->node($value, $slot)
                : $this->nodes($value, $slot, $field === 'children' && LineEndBlanks::holdsLines($this->read->kind($node)));
            if ($changed !== $value) {
                $changes[$field] = $changed;
            }
        }

        return $changes === [] ? $node : $this->read->with($node, $changes);
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param string $slot
     * @param bool $atLineEnd
     *
     * @return array<DecodedValue>
     */
    private function nodes(array $nodes, string $slot, bool $atLineEnd): array
    {
        $out = [];
        $behind = 0;
        foreach ($nodes as $at => $node) {
            if ($behind > 0) {
                $behind--;
                $this->removed[$slot][] = (int)$at;

                continue;
            }
            $path = $slot . '/' . $at;
            $length = $node instanceof NonBreakingSpace && isset($this->lost[$path])
                ? $this->lineEnd($nodes, (int)$at, $atLineEnd) : 0;
            if ($length === 0) {
                $node = match (true) {
                    $node instanceof Node => $this->node($node, $path),
                    is_array($node) => $this->nodes($node, $path, false),
                    default => $node,
                };
                if (is_int($at)) {
                    $out[] = $node;
                } else {
                    $out[$at] = $node;
                }

                continue;
            }
            $behind = $length - 1;
            $this->keep($slot, (int)$at, $length);
            $last = array_key_last($out);
            $text = $last === null ? null : $out[$last];
            if ($last !== null && $text instanceof Text && !$this->read->hasAny($text, LineEndBlanks::KEEPING_FIELDS)) {
                $out[$last] = $this->read->withValue($text, $text->value . "\u{A0}");
                $this->removed[$slot][] = (int)$at;
            } else {
                $out[] = new Text("\u{A0}");
                $this->replaced[$path . '/value'] = true;
            }
        }

        return $out;
    }

    /**
     * How many nodes from the space at `$at` on end their line, 0 where the space ends none.
     *
     * @param array<DecodedValue> $nodes
     * @param int $at
     * @param bool $atLineEnd
     */
    private function lineEnd(array $nodes, int $at, bool $atLineEnd): int
    {
        $behind = $nodes[$at + 1] ?? null;
        if ($behind instanceof Text && preg_match('/\A\r[ \t]*\n/', $behind->value) === 1) {
            return 1;
        }
        $length = $behind instanceof Text && preg_match(self::ONLY_CR, $behind->value) === 1 ? 2 : 1;
        $next = $nodes[$at + $length] ?? null;

        return ($next === null ? $atLineEnd : $next instanceof SoftBreak) ? $length : 0;
    }

    /**
     * Keeps the losses of the line end, which the spelled tree no longer shows.
     */
    private function keep(string $slot, int $at, int $length): void
    {
        for ($end = $at + $length; $at < $end; $at++) {
            $path = $slot . '/' . $at;
            foreach ($this->losses as $entry) {
                if ($entry->path === $path || $entry->path === $path . '/value') {
                    $this->kept[] = $entry;
                }
            }
        }
    }
}

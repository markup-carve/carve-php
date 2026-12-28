<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-117: what a table holds beside the cells of its rows: the caption, the columns, the groups and the comments. A
 * repaired row gives back none of them, so each keeps the report of its loss.
 *
 * @internal
 */
final class TableFrames
{
    /**
     * The supplied tables without the cells of their rows.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Table>
     */
    private array $husks = [];

    /**
     * The indexes of the supplied tables by path.
     *
     * @var array<string, int>|null
     */
    private ?array $indexes = null;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\CellPrints $prints
     * @param array<int, \MarkupCarve\Carve\Ast\Node\Table> $tables The supplied tables.
     * @param array<int, string> $paths Their paths.
     * @param \MarkupCarve\Carve\Writer\LossEntry $entries
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly CellPrints $prints,
        private readonly array $tables,
        private readonly array $paths,
        private readonly LossEntry $entries = new LossEntry(),
    ) {
    }

    /**
     * Whether `$read` holds what stands at `$path` of the supplied tree, in the table `$at`, the cells of its rows aside.
     */
    public function isHeld(string $path, int $at, Table $read): bool
    {
        $wanted = $this->husk($at);
        $back = $this->bare($read);
        $steps = explode('/', substr($path, strlen($this->paths[$at]) + 1));
        [$last, $held] = [$wanted, $back];
        foreach ($steps[0] === '' ? [] : $steps as $step) {
            $wanted = $this->read->step($wanted, $step);
            if ($wanted === null) {
                break;
            }
            $back = $back === null ? null : $this->read->step($back, $step);
            [$last, $held] = [$wanted, $back];
        }
        if ($last instanceof Node || $held instanceof Node || $held === null) {
            return $last instanceof Node && $held instanceof Node && $this->prints->of($last) === $this->prints->of($held);
        }
        foreach ($last as $at => $node) {
            $other = $held[$at] ?? null;
            if (!$node instanceof Node || !$other instanceof Node || $this->prints->of($node) !== $this->prints->of($other)) {
                return false;
            }
        }

        return count($last) === count($held);
    }

    /**
     * The index of the supplied table at `$path`.
     */
    public function indexOf(string $path): ?int
    {
        $this->indexes ??= array_flip($this->paths);

        return $this->indexes[$path] ?? null;
    }

    /**
     * Whether `$read` is the table `$at` but for the cells of its rows, its empty groups and a missing caption, which
     * `missing()` reports. Where more differs, the report of the columns can be the only one of that loss.
     */
    public function holdsFrame(int $at, Table $read): bool
    {
        return $this->holdsTable($this->husk($at), $read);
    }

    /**
     * `holdsFrame()` for the table `$wanted`.
     */
    public function holdsTable(Table $wanted, Table $read): bool
    {
        $wanted = $this->bare($wanted);
        $wanted = $read->caption === null ? $this->read->without($wanted, 'caption') : $wanted;

        return $this->framePrint($wanted) === $this->framePrint($this->bare($read));
    }

    private function framePrint(Table $husk): string
    {
        $groups = array_filter(
            $husk->children,
            fn (Node $group): bool => $group instanceof Comment || $this->read->childList($group) !== [],
        );

        return $this->prints->of($this->read->withChildren($husk, array_values($groups)));
    }

    /**
     * The comments, their last blanks, the empty groups and the captions that the tables of the source lack and that no
     * report names.
     *
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $kept
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function missing(array $read, array $kept): array
    {
        $lost = [];
        foreach ($this->tables as $at => $table) {
            if (isset($read[$at])) {
                array_push($lost, ...$this->lacking($table, $this->paths[$at], $read[$at]->table));
            }
        }
        if ($lost === []) {
            return [];
        }
        $named = $this->withAncestors($kept);
        $whole = array_fill_keys(array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $kept), true);

        $tables = array_flip($this->paths);

        return array_values(array_filter($lost, function (Diagnostic $entry) use ($named, $whole, $tables): bool {
            $path = (string)$entry->path;
            // The comment is there, so the loss of its group says nothing about its blank.
            if ($entry->code->value === 'field-unspellable') {
                return !isset($named[$path]) && !$this->standsIn($this->tablePath($path, $tables), $whole);
            }

            // A report of the node, of a part of it or of what it stands in is enough.
            return !isset($named[$path]) && !$this->standsIn($path, $whole);
        }));
    }

    /**
     * The path of the innermost table that `$path` stands in.
     *
     * @param string $path
     * @param array<string, int> $tables
     */
    private function tablePath(string $path, array $tables): string
    {
        while ($path !== '' && !isset($tables[$path])) {
            $path = substr($path, 0, (int)strrpos($path, '/'));
        }

        return $path;
    }

    /**
     * The paths of `$entries` and of all that they stand in.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string, true>
     */
    private function withAncestors(array $entries): array
    {
        $named = [];
        foreach ($entries as $entry) {
            for ($path = (string)$entry->path; $path !== ''; $path = substr($path, 0, (int)strrpos($path, '/'))) {
                $named[$path] = true;
            }
        }

        return $named;
    }

    /**
     * @param string $path
     * @param array<string, true> $nodes
     */
    private function standsIn(string $path, array $nodes): bool
    {
        for ($at = $path; $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($nodes[$at])) {
                return true;
            }
        }

        return isset($nodes['']);
    }

    /**
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function lacking(Table $table, string $path, Table $read): array
    {
        $held = [];
        foreach ($this->parts($read, '') as $part) {
            $print = $this->sign($part);
            $held[$print] = ($held[$print] ?? 0) + 1;
        }
        $lost = [];
        // An equal comment behind the rows is another one.
        $front = (new FrontComments($this->read, $table, $path))->front;
        foreach ($this->parts($table, $path) as $at => $part) {
            $print = $this->sign($part);
            if (!isset($front[$at]) && ($held[$print] ?? 0) > 0) {
                $held[$print]--;
                if ($part instanceof Comment && $part->value !== rtrim($part->value, " \t")) {
                    $lost[] = $this->entries->field($part, $at, 'value');
                }
            } else {
                $lost[] = $this->entries->node($part, $at);
            }
        }
        if ($table->caption !== null && $read->caption === null) {
            $lost[] = $this->entries->node($table->caption, $path . '/caption');
        }

        return $lost;
    }

    /**
     * The comments of a table and its groups without a row, by path.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function parts(Table $table, string $path): array
    {
        $parts = [];
        foreach ($table->children as $g => $group) {
            $at = $path . '/children/' . $g;
            $children = $group instanceof Comment ? [] : $this->read->childList($group);
            if ($children === []) {
                $parts[$at] = $group;
            }
            foreach ($children as $r => $child) {
                if (!$child instanceof TableRow) {
                    $parts[$at . '/children/' . $r] = $child;
                }
            }
        }

        return $parts;
    }

    /**
     * A line comment ends without blanks, which `lacking()` reports at its value.
     */
    private function sign(Node $part): string
    {
        return $part->type()->value . ' ' . ($part instanceof Comment ? trim($part->value, " \t") : '');
    }

    private function husk(int $at): Table
    {
        return $this->husks[$at] ??= $this->bare($this->tables[$at]);
    }

    private function bare(Table $table): Table
    {
        $groups = [];
        foreach ($table->children as $g => $group) {
            $groups[$g] = $group instanceof Comment ? $group : $this->read->withChildren($group, array_map(
                static fn (Node $child): Node => $child instanceof TableRow ? new TableRow([]) : $child,
                $this->read->childList($group),
            ));
        }

        return $this->read->withChildren($table, $groups);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * The tables of a tree in a document of their own, with the changes that the writer makes to each cell (`FlatSlots`).
 *
 * @internal
 */
final class FlatTables
{
    /**
     * A pass can leave work for the next one: blocks, then marks and breaks, then blanks.
     *
     * @var int
     */
    private const PASSES = 4;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\FormTable>
     */
    public readonly array $tables;

    /**
     * @var array<\MarkupCarve\Carve\Writer\FlatSlots>
     */
    private array $passes = [];

    /**
     * @var array<string>
     */
    private readonly array $paths;

    private readonly CellForms $forms;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, \MarkupCarve\Carve\Ast\Node\Table> $tables The tables by path.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The reports of the write.
     */
    public function __construct(NodeRead $read, array $tables, array $entries)
    {
        $lost = new LostPlaces($read, $tables, $entries);
        $this->paths = array_keys($tables);
        $document = $read->document(array_values($tables));
        $document = $this->withoutEndBlanks($read, $document) ?? $document;
        for ($pass = 0; $pass < self::PASSES; $pass++) {
            $flat = FlatSlots::of($read, $document);
            if ($flat === null) {
                break;
            }
            $this->passes[] = $flat;
            $document = $read->withChildren($document, $flat->children);
        }
        $this->forms = new CellForms($read, true);
        $flatTables = [];
        foreach ($read->childList($document) as $at => $table) {
            if ($table instanceof Table) {
                $flatTables[$at] = $this->forms->table($table, '/children/' . $at, $lost, $this->paths[$at]);
            }
        }
        $this->tables = $flatTables;
    }

    /**
     * C2-W-151: `$node` without the blanks in front of its soft breaks; null where it has none.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param T $node
     *
     * @return T|null
     */
    private function withoutEndBlanks(NodeRead $read, Node $node): ?Node
    {
        $nodes = $read->childList($node);
        $changed = $nodes;
        $endsLine = false;
        foreach (array_reverse($nodes, true) as $at => $child) {
            if (!$child instanceof Text) {
                $changed[$at] = $this->withoutEndBlanks($read, $child) ?? $child;
                $endsLine = $child instanceof SoftBreak;

                continue;
            }
            $value = $endsLine ? rtrim($child->value, " \t") : $child->value;
            $changed[$at] = $value === $child->value ? $child : $read->withValue($child, $value);
            $endsLine = $endsLine && $value === '';
        }

        return $changed === $nodes ? null : $read->withChildren($node, $changed);
    }

    /**
     * What the cells cannot spell, by its path in the supplied tree.
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(): array
    {
        return $this->located($this->forms->losses);
    }

    /**
     * `$entries` by their paths in the supplied tree.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function located(array $entries): array
    {
        foreach (array_reverse($this->passes) as $pass) {
            $entries = $pass->losses($entries);
        }
        $located = [];
        $paths = new LossEntry();
        foreach ($entries as $entry) {
            $path = $this->path((string)$entry->path);
            $located[$path] ??= $paths->at($entry, $path);
        }

        return $located;
    }

    /**
     * The path in the supplied tree of a table or of a row or cell in one.
     */
    public function path(string $path): string
    {
        $parts = explode('/', $path, 4);

        return $this->paths[(int)($parts[2] ?? 0)] . (isset($parts[3]) ? '/' . $parts[3] : '');
    }
}

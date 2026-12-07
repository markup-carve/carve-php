<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Value\DocumentData;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeData;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Json\PatchOp;
use MarkupCarve\Carve\Json\PatchOperation;
use stdClass;

/**
 * Carries declared `carve.identity` host IDs from the previous tree to the nodes the session matched in the next one.
 *
 * @internal
 */
final class EditorHostIds
{
    /**
     * @var string
     */
    private const EXTENSION = 'carve.identity';

    /**
     * @var string
     */
    private const VERSION = '1';

    /**
     * The host ID each path of the next tree takes.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Value\JsonValue>
     */
    private array $hosts = [];

    /**
     * @var array<string, string> Path by session ID in the next tree.
     */
    private readonly array $newPaths;

    /**
     * @var array<string, string> Session ID by path in the previous tree.
     */
    private readonly array $oldIds;

    /**
     * @param \MarkupCarve\Carve\Ast\EditorTreeMap $prior
     * @param \MarkupCarve\Carve\Ast\EditorTreeMap $next
     * @param list<\MarkupCarve\Carve\Ast\EditorNodeId> $oldIdentity
     * @param list<\MarkupCarve\Carve\Ast\EditorNodeId> $identity
     * @param list<\MarkupCarve\Carve\Ast\EditorChange> $changes
     */
    private function __construct(
        private readonly EditorTreeMap $prior,
        private readonly EditorTreeMap $next,
        array $oldIdentity,
        array $identity,
        private readonly array $changes,
    ) {
        $oldIds = [];
        foreach ($oldIdentity as $entry) {
            $oldIds[$entry->path] = $entry->id;
        }
        $newPaths = [];
        foreach ($identity as $entry) {
            $newPaths[$entry->id] = $entry->path;
        }
        $this->oldIds = $oldIds;
        $this->newPaths = $newPaths;
    }

    /**
     * The next tree with the declaration and the carried host IDs; the tree itself when the previous one declares none.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Ast\EditorTreeMap $next The map of `$tree`.
     * @param \MarkupCarve\Carve\Ast\Generated\Document $priorTree
     * @param \MarkupCarve\Carve\Ast\EditorTreeMap $prior The map of `$priorTree`.
     * @param list<\MarkupCarve\Carve\Ast\EditorNodeId> $oldIdentity
     * @param list<\MarkupCarve\Carve\Ast\EditorNodeId> $identity
     * @param list<\MarkupCarve\Carve\Ast\EditorChange> $changes
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    public static function carry(
        Document $tree,
        EditorTreeMap $next,
        Document $priorTree,
        EditorTreeMap $prior,
        array $oldIdentity,
        array $identity,
        array $changes,
        ?Options $options,
    ): Document {
        $declaration = self::declaration($priorTree);
        if ($declaration === null) {
            return $tree;
        }
        $carrier = new self($prior, $next, $oldIdentity, $identity, $changes);
        $paths = [];
        foreach ($oldIdentity as $entry) {
            $paths[$entry->id] = $entry->path;
        }
        foreach ($identity as $entry) {
            if (preg_match('~/columns/\d+$~', $entry->path) !== 1) {
                $carrier->carryHostId($paths[$entry->id] ?? null, $entry->path);
            }
        }
        $carrier->carryColumnIds();

        return $carrier->apply(self::declared($tree, $declaration), $options);
    }

    private static function declaration(Document $tree): ?DocumentExtensionsItem
    {
        foreach ($tree->extensions ?? [] as $entry) {
            if ($entry->name === self::EXTENSION && $entry->version === self::VERSION) {
                return $entry;
            }
        }

        return null;
    }

    private static function declared(Document $tree, DocumentExtensionsItem $declaration): Document
    {
        foreach ($tree->extensions ?? [] as $entry) {
            if ($entry->name === self::EXTENSION) {
                return $tree;
            }
        }

        return $tree->withExtensions([...$tree->extensions ?? [], $declaration]);
    }

    /**
     * Writes the host IDs into the tree as tree patch operations, keeping any other data of their nodes.
     */
    private function apply(Document $tree, ?Options $options): Document
    {
        if ($this->hosts === []) {
            return $tree;
        }
        $operations = [];
        foreach ($this->hosts as $path => $host) {
            // A declared version 1 host ID is an `{"id": ...}` object; the tree reader refuses any other.
            $value = json_decode($host->json, false, 4096, JSON_THROW_ON_ERROR);
            if (!$value instanceof stdClass) {
                continue;
            }
            $operations[] = self::data($this->next->at($path)) === null
                ? new PatchOperation(PatchOp::Add, $path . '/data', (object)[self::EXTENSION => $value])
                : new PatchOperation(PatchOp::Add, $path . '/data/' . self::EXTENSION, $value);
        }

        return Carve::applyPatch(
            $tree,
            $operations,
            null,
            $options === null || $options->extensions === [] ? null : new Options(extensions: $options->extensions),
        );
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\Value\DataValue>|null
     */
    private static function data(?Node $node): ?array
    {
        $data = $node !== null && property_exists($node, 'data') ? $node->data : null;

        return $data instanceof NodeData || $data instanceof DocumentData ? $data->items : null;
    }

    private static function hostOf(?Node $node): ?JsonValue
    {
        $host = self::data($node)[self::EXTENSION] ?? null;

        return $host instanceof JsonValue ? $host : null;
    }

    private function carryHostId(?string $oldPath, string $path): void
    {
        if ($oldPath === null) {
            return;
        }
        $old = $this->prior->at($oldPath);
        $next = $this->next->at($path);
        if ($old === null || $next === null || $old->type() !== $next->type()) {
            return;
        }
        $host = self::hostOf($old);
        if ($host !== null) {
            $this->hosts[$path] = $host;
        }
    }

    /**
     * Table columns have no source range. Their cells supply the column mapping after an edit.
     */
    private function carryColumnIds(): void
    {
        $oldTables = $this->prior->pathsOf(NodeType::Table);
        $sameCount = count($oldTables) === count($this->next->pathsOf(NodeType::Table));
        foreach ($oldTables as $oldPath) {
            $oldTable = $this->prior->at($oldPath);
            if (!$oldTable instanceof Table) {
                continue;
            }
            $newPath = $this->tableDestination($oldTable, $oldPath, $sameCount);
            $newTable = $newPath === null ? null : $this->next->at($newPath);
            if ($newPath === null || !$newTable instanceof Table) {
                continue;
            }
            $matched = $this->matchedColumnDestinations($oldTable, $oldPath, $newPath);
            foreach ($oldTable->columns as $column => $value) {
                $host = self::hostOf($value);
                if ($host === null) {
                    continue;
                }
                $index = $matched[$column] ?? $this->columnDestination($oldTable, $newTable, $oldPath, $newPath, $column, true);
                if (!isset($matched[$column]) && in_array($index, $matched, true)) {
                    continue;
                }
                if ($index !== null && isset($newTable->columns[$index])) {
                    $this->hosts[$newPath . '/columns/' . $index] = $host;
                }
            }
        }
    }

    /**
     * Reserve destinations established by surviving cells before trying an index fallback.
     *
     * @return array<int, int>
     */
    private function matchedColumnDestinations(Table $oldTable, string $oldPath, string $newPath): array
    {
        $matched = [];
        foreach (array_keys($oldTable->columns) as $column) {
            $match = $this->columnDestination($oldTable, null, $oldPath, $newPath, $column, false);
            if ($match !== null) {
                $matched[$column] = $match;
            }
        }

        return $matched;
    }

    /**
     * Find the same table by its session ID, a surviving cell, or a partial edit at an unchanged table count.
     */
    private function tableDestination(Table $oldTable, string $oldPath, bool $sameCount): ?string
    {
        $id = $this->oldIds[$oldPath] ?? null;
        $matched = $id === null ? null : ($this->newPaths[$id] ?? null);
        $matched ??= $this->tablePathFromCells($oldPath);
        if ($matched === null && $sameCount && $this->continuingTable($oldTable)) {
            $candidate = $this->next->at($oldPath);
            if ($candidate !== null && $this->sameShiftedStart($oldTable, $candidate)) {
                $matched = $oldPath;
            }
        }

        return $matched !== null && $this->next->at($matched) instanceof Table ? $matched : null;
    }

    private function tablePathFromCells(string $oldPath): ?string
    {
        $pattern = '~^' . preg_quote($oldPath, '~') . '/children/\d+/children/\d+/children/\d+$~';
        $candidate = null;
        foreach ($this->oldIds as $path => $id) {
            $mapped = $this->newPaths[$id] ?? null;
            if (
                $mapped === null || !preg_match($pattern, $path)
                || !preg_match('~^(.*)/children/\d+/children/\d+/children/\d+$~', $mapped, $match)
            ) {
                continue;
            }
            if (($candidate !== null && $candidate !== $match[1]) || !$this->next->at($match[1]) instanceof Table) {
                return null;
            }
            $candidate = $match[1];
        }

        return $candidate;
    }

    private function sameShiftedStart(Node $old, Node $next): bool
    {
        $oldPos = self::position($old);
        $nextPos = self::position($next);
        if ($oldPos === null || $nextPos === null) {
            return false;
        }
        $start = $oldPos->startOffset;
        $delta = 0;
        foreach ($this->changes as $change) {
            if ($change->to > $start) {
                break;
            }
            $delta += strlen($change->insert) - ($change->to - $change->from);
        }

        return $nextPos->startOffset === $start + $delta;
    }

    private static function position(Node $node): ?Position
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? $pos : null;
    }

    /**
     * The column of the new table that a cell of the old column moved to; with `$tableContinues`, the same index
     * when no cell moved and the column count is unchanged.
     */
    private function columnDestination(
        Table $oldTable,
        ?Table $newTable,
        string $oldPath,
        string $newPath,
        int $column,
        bool $tableContinues,
    ): ?int {
        $pattern = '~^' . preg_quote($newPath, '~') . '/children/\d+/children/\d+/children/(\d+)$~';
        foreach ($oldTable->children as $body => $group) {
            $rows = property_exists($group, 'children') && is_array($group->children) ? $group->children : [];
            foreach (array_keys($rows) as $row) {
                $cellPath = $oldPath . '/children/' . $body . '/children/' . $row . '/children/' . $column;
                $id = $this->oldIds[$cellPath] ?? null;
                $path = $id === null ? null : ($this->newPaths[$id] ?? null);
                if ($path !== null && preg_match($pattern, $path, $match)) {
                    return (int)$match[1];
                }
            }
        }

        return $tableContinues && $newTable !== null && count($oldTable->columns) === count($newTable->columns) ? $column : null;
    }

    /**
     * Whether edits leave the table's opening and closing delimiters in place.
     */
    private function continuingTable(Table $table): bool
    {
        $pos = $table->pos;
        if ($pos === null) {
            return false;
        }
        $start = $pos->startOffset;
        $end = $pos->endOffset;
        $inside = false;
        foreach ($this->changes as $change) {
            if ($change->to <= $start || $change->from >= $end) {
                continue;
            }
            if ($change->from <= $start || $change->to >= $end - 1) {
                return false;
            }
            $inside = true;
        }

        return $inside;
    }
}

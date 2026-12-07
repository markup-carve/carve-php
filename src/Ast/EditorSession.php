<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Options;

/**
 * Source-authoritative UTF-8 editor state. Edit ranges are byte offsets. Declared version 1 `carve.identity` host IDs
 * follow uniquely matched nodes across reparses; parsing alone does not generate them.
 *
 * @phpstan-type MappedNode array{path: string, startByte: int, endByte: int, type: string, tokens: array<mixed>}
 * @phpstan-type Snapshot array{
 *     source: string, revision: int, ast: array<string, mixed>, layout: array<string, mixed>,
 *     identity: array{version: 1, session: string, nodes: list<array{id: string, path: string}>},
 *     nodes: list<array{path: string, startByte: int, endByte: int, type: string, tokens: array<mixed>}>,
 *     parsedSourceBytes: int, reusedPreviousTree: bool, encoding: 'utf-8',
 *     changedPaths?: list<string>
 * }
 */
final class EditorSession
{
    /**
     * @var array<string, list<array{list<string>, list<string>}>>|null
     */
    private static ?array $slotPaths = null;

    /**
     * @phpstan-var Snapshot
     * @var array<string, mixed>
     */
    private array $current;

    /**
     * @var array<string, string>
     */
    private array $ids = [];

    /**
     * @var array<string, string>
     */
    private array $signatures = [];

    private int $nextId = 0;

    private readonly string $session;

    /**
     * @var array<mixed>|null
     */
    private readonly ?array $priorAst;

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $priorTree
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    public function __construct(string $source, private readonly ?Options $options = null, ?Document $priorTree = null)
    {
        $this->validUtf8($source);
        if ($priorTree !== null) {
            Carve::validateTree(
                $priorTree,
                $options === null || $options->extensions === [] ? null : new Options(extensions: $options->extensions),
            );
        }
        $decodedPrior = $priorTree === null ? null : json_decode(Carve::encodeTree($priorTree), true, 512, JSON_THROW_ON_ERROR);
        $this->priorAst = is_array($decodedPrior) ? $decodedPrior : null;
        $this->session = bin2hex(random_bytes(16));
        $this->current = $this->build($source, 0, null);
    }

    /**
     * @phpstan-return Snapshot
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return $this->current;
    }

    /**
     * Apply sorted, non-overlapping changes in the previous snapshot.
     *
     * @phpstan-return Snapshot
     *
     * @param array<mixed> $changes `EditorChange` objects in source order, not overlapping; anything else is refused.
     *
     * @throws \MarkupCarve\Carve\Ast\EditorChangeError
     *
     * @return array<string, mixed>
     */
    public function update(array $changes): array
    {
        if (!array_is_list($changes)) {
            throw new EditorChangeError('Editor changes must be a list.');
        }
        $before = $this->current;
        $old = $before['source'];
        $cursor = 0;
        $parts = [];
        $validated = [];
        foreach ($changes as $edit) {
            if (!$edit instanceof EditorChange) {
                throw new EditorChangeError('An editor change must be an EditorChange.');
            }
            if ($edit->from < $cursor || $edit->to < $edit->from || $edit->to > strlen($old)) {
                throw new EditorChangeError('Invalid or overlapping editor change.');
            }
            $change = ['from' => $edit->from, 'to' => $edit->to, 'insert' => $edit->insert];
            foreach ([$change['from'], $change['to']] as $at) {
                if ($at < strlen($old) && (ord($old[$at]) & 0xc0) === 0x80) {
                    throw new EditorChangeError('Editor change splits a UTF-8 scalar.');
                }
            }
            $this->validUtf8($change['insert']);
            $parts[] = substr($old, $cursor, $change['from'] - $cursor);
            $parts[] = $change['insert'];
            $cursor = $change['to'];
            $validated[] = $change;
        }
        $parts[] = substr($old, $cursor);
        $source = implode('', $parts);
        $fast = count($validated) === 1 ? $this->reparseParagraph($source, $validated[0]) : null;
        $next = $this->build($source, $before['revision'] + 1, $fast, $validated);
        $oldIds = array_column($before['identity']['nodes'], 'id', 'path');
        $newIds = array_column($next['identity']['nodes'], 'id', 'path');
        $changed = [];
        foreach (array_unique([...array_keys($oldIds), ...array_keys($newIds)]) as $path) {
            if (($oldIds[$path] ?? null) !== ($newIds[$path] ?? null)) {
                $changed[] = $path;
            }
        }
        $next['changedPaths'] = $changed;
        $this->current = $next;

        return $next;
    }

    /**
     * @phpstan-return Snapshot
     *
     * @param string $source
     * @param int $revision
     * @param array{ast: array<string, mixed>, layout: array<string, mixed>, parsedBytes: int}|null $fast
     * @param list<array{from: int, to: int, insert: string}> $changes
     *
     * @throws \InvalidArgumentException
     *
     * @return array<string, mixed>
     */
    private function build(string $source, int $revision, ?array $fast, array $changes = []): array
    {
        if ($fast === null) {
            $parsed = Carve::parseWithLayout($source, $this->options);
            $ast = json_decode(Carve::encodeTree($parsed->tree), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($ast)) {
                throw new InvalidArgumentException('Parsed tree must be an object.');
            }
            $layout = $parsed->layout->toArray();
        } else {
            $ast = $fast['ast'];
            $layout = $fast['layout'];
        }
        if (
            $revision === 0 && $this->priorAst !== null
            && self::sourceShape($this->priorAst) !== self::sourceShape($ast)
        ) {
            throw new InvalidArgumentException('Prior tree does not describe the editor source.');
        }
        $nodes = [];
        $signatures = [];
        $attrs = [];
        self::nodes($ast, '', $nodes, $signatures, $attrs);
        $nodes = EditorTokens::add($nodes, $attrs, $source);
        $previousNodes = $revision === 0 ? [] : $this->current['nodes'];
        $identity = $this->identityFor($nodes, $signatures, $previousNodes, $changes);
        $prior = $revision === 0 ? $this->priorAst : $this->current['ast'];
        if (is_array($prior)) {
            $oldIdentity = $revision === 0 ? $identity : $this->current['identity']['nodes'];
            self::carryHostIdentity($ast, $prior, $oldIdentity, $identity, $changes);
        }

        return [
            'parsedSourceBytes' => $fast['parsedBytes'] ?? strlen($source),
            'reusedPreviousTree' => $fast !== null,
            'revision' => $revision,
            'encoding' => 'utf-8',
            'source' => $source,
            'ast' => $ast,
            'layout' => $layout,
            'nodes' => $nodes,
            'identity' => ['version' => 1, 'session' => $this->session, 'nodes' => $identity],
        ];
    }

    /**
     * @param list<MappedNode> $nodes
     * @param array<string, string> $signatures
     * @param list<MappedNode> $previousNodes
     * @param list<array{from: int, to: int, insert: string}> $changes
     *
     * @return list<array{id: string, path: string}>
     */
    private function identityFor(array $nodes, array $signatures, array $previousNodes, array $changes): array
    {
        $previousByRange = [];
        foreach ($previousNodes as $old) {
            if ($old['path'] === '') {
                continue;
            }
            $range = $this->shiftedRange($old['startByte'], $old['endByte'], $changes);
            if ($range !== null) {
                $signature = $this->signatures[$old['path']] ?? '';
                $key = $signature . ':' . $range[0] . ':' . $range[1];
                $previousByRange[$key][] = $old['path'];
            }
        }
        $identity = [];
        $ids = [];
        $usedIds = [];
        foreach ($nodes as $node) {
            $path = $node['path'];
            $id = null;
            if ($path === '') {
                $id = $this->ids[$path] ?? null;
            }
            $key = $signatures[$path] . ':' . $node['startByte'] . ':' . $node['endByte'];
            $candidates = $previousByRange[$key] ?? [];
            if ($id === null && count($candidates) === 1) {
                $id = $this->ids[$candidates[0]] ?? null;
            }
            if ($id === null || isset($usedIds[$id])) {
                $id = 'n' . ++$this->nextId;
            }
            $usedIds[$id] = true;
            $identity[] = ['id' => $id, 'path' => $path];
            $ids[$path] = $id;
        }
        $this->ids = $ids;
        $this->signatures = $signatures;

        return $identity;
    }

    /**
     * Carry only host ids where the session matched the old and new node.
     *
     * @param array<string, mixed> $ast
     * @param array<string, mixed> $prior
     * @param list<array{id: string, path: string}> $oldIdentity
     * @param list<array{id: string, path: string}> $identity
     * @param list<array{from: int, to: int, insert: string}> $changes
     */
    private static function carryHostIdentity(array &$ast, array $prior, array $oldIdentity, array $identity, array $changes): void
    {
        $declaration = self::identityDeclaration($prior);
        if ($declaration === null) {
            return;
        }
        if (!is_array($ast['extensions'] ?? null)) {
            $ast['extensions'] = [];
        }
        if (!in_array('carve.identity', array_column($ast['extensions'], 'name'), true)) {
            $ast['extensions'][] = $declaration;
        }
        $paths = array_column($oldIdentity, 'path', 'id');
        foreach ($identity as $entry) {
            if (preg_match('~/columns/\d+$~', $entry['path'])) {
                continue;
            }
            self::carryHostId($ast, $prior, $paths[$entry['id']] ?? null, $entry['path']);
        }
        self::carryColumnIds($ast, $prior, $oldIdentity, $identity, $changes);
    }

    /**
     * Table columns have no source range. Their cells supply the column mapping after an edit.
     *
     * @param array<string, mixed> $ast
     * @param array<string, mixed> $prior
     * @param list<array{id: string, path: string}> $oldIdentity
     * @param list<array{id: string, path: string}> $identity
     * @param list<array{from: int, to: int, insert: string}> $changes
     */
    private static function carryColumnIds(array &$ast, array $prior, array $oldIdentity, array $identity, array $changes): void
    {
        $oldIds = array_column($oldIdentity, 'id', 'path');
        $newPaths = array_column($identity, 'path', 'id');
        $oldTables = self::tablePaths($prior);
        $sameCount = count($oldTables) === count(self::tablePaths($ast));
        foreach ($oldTables as $oldPath) {
            $oldTable = self::nodeAt($prior, $oldPath);
            if ($oldTable === null) {
                continue;
            }
            $destination = self::tableDestination($ast, $oldTable, $oldPath, $oldIds, $newPaths, $changes, $sameCount);
            if ($destination === null) {
                continue;
            }
            [$newPath, $newTable] = $destination;
            $columns = $oldTable['columns'] ?? [];
            $matchedColumns = self::matchedColumnDestinations($oldTable, $newTable, $oldPath, $newPath, $oldIds, $newPaths);
            foreach (array_values(is_array($columns) ? $columns : []) as $column => $value) {
                self::carryOneColumnId(
                    $ast,
                    $oldTable,
                    $newTable,
                    $oldPath,
                    $newPath,
                    $column,
                    $value,
                    $oldIds,
                    $newPaths,
                    $matchedColumns,
                );
            }
        }
    }

    /**
     * Carry one column ID after cell-matched destinations are reserved.
     *
     * @param array<string, mixed> $ast
     * @param array<mixed> $oldTable
     * @param array<mixed> $newTable
     * @param string $newPath
     * @param string $oldPath
     * @param int $column
     * @param mixed $value
     * @param array<string, string> $oldIds
     * @param array<string, string> $newPaths
     * @param array<int, int> $matched
     */
    private static function carryOneColumnId(
        array &$ast,
        array $oldTable,
        array $newTable,
        string $oldPath,
        string $newPath,
        int $column,
        mixed $value,
        array $oldIds,
        array $newPaths,
        array $matched,
    ): void {
        $data = is_array($value) ? ($value['data'] ?? null) : null;
        $host = is_array($data) ? ($data['carve.identity'] ?? null) : null;
        if ($host === null) {
            return;
        }
        $index = $matched[$column] ?? self::columnDestination($oldTable, $newTable, $oldPath, $newPath, $column, $oldIds, $newPaths, true);
        if (self::reservedByAnotherColumn($index, $column, $matched)) {
            return;
        }
        if ($index !== null && is_array($newTable['columns'] ?? null) && isset($newTable['columns'][$index])) {
            self::setHostIdentity($ast, $newPath . '/columns/' . $index, $host);
        }
    }

    /**
     * Tell whether another old column already claimed the destination.
     *
     * @param int|null $index
     * @param int $column
     * @param array<int, int> $matched
     */
    private static function reservedByAnotherColumn(?int $index, int $column, array $matched): bool
    {
        return !isset($matched[$column]) && in_array($index, $matched, true);
    }

    /**
     * Reserve destinations established by surviving cells before trying an index fallback.
     *
     * @param array<mixed> $oldTable
     * @param array<mixed> $newTable
     * @param string $oldPath
     * @param string $newPath
     * @param array<string, string> $oldIds
     * @param array<string, string> $newPaths
     *
     * @return array<int, int>
     */
    private static function matchedColumnDestinations(
        array $oldTable,
        array $newTable,
        string $oldPath,
        string $newPath,
        array $oldIds,
        array $newPaths,
    ): array {
        $columns = $oldTable['columns'] ?? [];
        $matched = [];
        foreach (is_array($columns) ? $columns : [] as $column => $_) {
            if (!is_int($column)) {
                continue;
            }
            $match = self::columnDestination($oldTable, $newTable, $oldPath, $newPath, $column, $oldIds, $newPaths, false);
            if ($match !== null) {
                $matched[$column] = $match;
            }
        }

        return $matched;
    }

    /**
     * Find the same table by its session ID, a surviving cell, or a partial edit at an unchanged table count.
     *
     * @param array<string, mixed> $ast
     * @param array<mixed> $oldTable
     * @param string $oldPath
     * @param array<string, string> $oldIds
     * @param array<string, string> $newPaths
     * @param list<array{from: int, to: int, insert: string}> $changes
     * @param bool $sameCount
     *
     * @return array{string, array<mixed>}|null
     */
    private static function tableDestination(
        array $ast,
        array $oldTable,
        string $oldPath,
        array $oldIds,
        array $newPaths,
        array $changes,
        bool $sameCount,
    ): ?array {
        $id = $oldIds[$oldPath] ?? null;
        $matched = $id === null ? null : ($newPaths[$id] ?? null);
        $matched ??= self::tablePathFromCells($ast, $oldPath, $oldIds, $newPaths);
        if ($matched === null && $sameCount && self::continuingTable($oldTable, $changes)) {
            $candidate = self::nodeAt($ast, $oldPath);
            if (is_array($candidate) && self::sameShiftedStart($oldTable, $candidate, $changes)) {
                $matched = $oldPath;
            }
        }
        $table = $matched === null ? null : self::nodeAt($ast, $matched);

        if ($matched === null || !is_array($table) || ($table['type'] ?? null) !== 'table') {
            return null;
        }

        return [$matched, $table];
    }

    /**
     * @param array<string, mixed> $ast
     * @param string $oldPath
     * @param array<string, string> $oldIds
     * @param array<string, string> $newPaths
     */
    private static function tablePathFromCells(array $ast, string $oldPath, array $oldIds, array $newPaths): ?string
    {
        $pattern = '~^' . preg_quote($oldPath, '~') . '/children/\d+/children/\d+/children/\d+$~';
        $candidate = null;
        foreach ($oldIds as $path => $id) {
            $mapped = $newPaths[$id] ?? null;
            if (
                $mapped === null || !preg_match($pattern, $path)
                || !preg_match('~^(.*)/children/\d+/children/\d+/children/\d+$~', $mapped, $match)
            ) {
                continue;
            }
            if (($candidate !== null && $candidate !== $match[1]) || (self::nodeAt($ast, $match[1])['type'] ?? null) !== 'table') {
                return null;
            }
            $candidate = $match[1];
        }

        return $candidate;
    }

    /**
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param list<array{from: int, to: int, insert: string}> $changes
     */
    private static function sameShiftedStart(array $old, array $next, array $changes): bool
    {
        $oldPos = $old['pos'] ?? null;
        $nextPos = $next['pos'] ?? null;
        $start = is_array($oldPos) ? ($oldPos['startOffset'] ?? null) : null;
        $nextStart = is_array($nextPos) ? ($nextPos['startOffset'] ?? null) : null;
        if (!is_int($start) || !is_int($nextStart)) {
            return false;
        }
        $delta = 0;
        foreach ($changes as $change) {
            if ($change['to'] > $start) {
                break;
            }
            $delta += strlen($change['insert']) - ($change['to'] - $change['from']);
        }

        return $nextStart === $start + $delta;
    }

    /**
     * Find tables in structural child lists.
     *
     * @param array<string, mixed> $tree
     *
     * @return list<string>
     */
    private static function tablePaths(array $tree): array
    {
        $paths = [];
        $pending = [[$tree, '']];
        while ($pending !== []) {
            [$node, $path] = array_pop($pending);
            if (($node['type'] ?? null) === 'table') {
                $paths[] = $path;
            }
            foreach ($node as $field => $value) {
                if (is_array($value) && array_is_list($value)) {
                    foreach ($value as $index => $child) {
                        if (is_array($child) && isset($child['type'])) {
                            $pending[] = [$child, $path . '/' . $field . '/' . $index];
                        }
                    }
                } elseif ($field === 'slots' && is_array($value)) {
                    foreach ($value as $slot => $children) {
                        if (!is_array($children)) {
                            continue;
                        }
                        foreach ($children as $index => $child) {
                            if (is_array($child) && isset($child['type'])) {
                                $pending[] = [$child, $path . '/slots/' . $slot . '/' . $index];
                            }
                        }
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * @param array<mixed> $oldTable
     * @param array<mixed> $newTable
     * @param string $oldPath
     * @param string $newPath
     * @param int $column
     * @param array<string, string> $oldIds
     * @param array<string, string> $newPaths
     * @param bool $tableContinues
     */
    private static function columnDestination(
        array $oldTable,
        array $newTable,
        string $oldPath,
        string $newPath,
        int $column,
        array $oldIds,
        array $newPaths,
        bool $tableContinues,
    ): ?int {
        $groups = $oldTable['children'] ?? [];
        foreach (is_array($groups) ? $groups : [] as $body => $group) {
            $rows = is_array($group) ? ($group['children'] ?? []) : [];
            foreach (is_array($rows) ? $rows : [] as $row => $_) {
                if (!is_int($body) || !is_int($row)) {
                    continue;
                }
                $cellPath = $oldPath . '/children/' . $body . '/children/' . $row . '/children/' . $column;
                $id = $oldIds[$cellPath] ?? null;
                $path = $id === null ? null : ($newPaths[$id] ?? null);
                $pattern = '~^' . preg_quote($newPath, '~') . '/children/\d+/children/\d+/children/(\d+)$~';
                if ($path !== null && preg_match($pattern, $path, $match)) {
                    return (int)$match[1];
                }
            }
        }

        $oldColumns = $oldTable['columns'] ?? [];
        $newColumns = $newTable['columns'] ?? [];

        return self::sameColumn($oldColumns, $newColumns, $column, $tableContinues);
    }

    private static function sameColumn(mixed $old, mixed $next, int $column, bool $tableContinues): ?int
    {
        return $tableContinues && is_array($old) && is_array($next) && count($old) === count($next)
            ? $column : null;
    }

    /**
     * Whether edits leave the table's opening and closing delimiters in place.
     *
     * @param array<mixed> $table
     * @param list<array{from: int, to: int, insert: string}> $changes
     */
    private static function continuingTable(array $table, array $changes): bool
    {
        $pos = $table['pos'] ?? null;
        if (!is_array($pos) || !is_int($pos['startOffset'] ?? null) || !is_int($pos['endOffset'] ?? null)) {
            return false;
        }
        $start = $pos['startOffset'];
        $end = $pos['endOffset'];
        $inside = false;
        foreach ($changes as $change) {
            if ($change['to'] <= $start || $change['from'] >= $end) {
                continue;
            }
            if ($change['from'] <= $start || $change['to'] >= $end - 1) {
                return false;
            }
            $inside = true;
        }

        return $inside;
    }

    /**
     * The authored node fields that must match the editor source before host IDs may transfer.
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function sourceShape(array $node): array
    {
        foreach (['pos', 'data', 'metadata', 'extensions', 'srcByteLength', 'stages'] as $field) {
            unset($node[$field]);
        }
        foreach ($node as &$part) {
            if (is_array($part)) {
                $part = self::sourceShape($part);
            }
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $prior
     *
     * @return array<string, mixed>|null
     */
    private static function identityDeclaration(array $prior): ?array
    {
        $entries = $prior['extensions'] ?? [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === 'carve.identity' && ($entry['version'] ?? null) === '1') {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $ast
     * @param array<string, mixed> $prior
     * @param string|null $oldPath
     * @param string $path
     */
    private static function carryHostId(array &$ast, array $prior, ?string $oldPath, string $path): void
    {
        if ($oldPath === null) {
            return;
        }
        $old = self::nodeAt($prior, $oldPath);
        $next = self::nodeAt($ast, $path);
        if (($old['type'] ?? null) !== ($next['type'] ?? null)) {
            return;
        }
        $data = $old['data'] ?? null;
        $host = is_array($data) ? ($data['carve.identity'] ?? null) : null;
        if ($host !== null) {
            self::setHostIdentity($ast, $path, $host);
        }
    }

    /**
     * @param array<string, mixed> $ast
     * @param string $path
     *
     * @return array<mixed>|null
     */
    private static function nodeAt(array $ast, string $path): ?array
    {
        $value = $ast;
        foreach (array_slice(explode('/', $path), 1) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }

        return is_array($value) ? $value : null;
    }

    /**
     * @param array<string, mixed> $ast
     * @param mixed $identity
     * @param string $path
     */
    private static function setHostIdentity(array &$ast, string $path, mixed $identity): void
    {
        $node = &$ast;
        foreach (array_slice(explode('/', $path), 1) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return;
            }
            $node = &$node[$part];
        }
        if (is_array($node)) {
            if (!is_array($node['data'] ?? null)) {
                $node['data'] = [];
            }
            $node['data']['carve.identity'] = $identity;
        }
    }

    /**
     * @param int $start
     * @param int $end
     * @param list<array{from: int, to: int, insert: string}> $changes
     *
     * @return array{int, int}|null
     */
    private function shiftedRange(int $start, int $end, array $changes): ?array
    {
        $delta = 0;
        foreach ($changes as $change) {
            if (
                ($change['from'] < $end && $change['to'] > $start)
                || ($change['from'] === $change['to'] && $change['from'] > $start && $change['from'] < $end)
            ) {
                return null;
            }
            if ($change['to'] <= $start) {
                $delta += strlen($change['insert']) - ($change['to'] - $change['from']);
            }
        }

        return [$start + $delta, $end + $delta];
    }

    /**
     * @param array<string, mixed> $node
     * @param string $path
     * @param list<MappedNode> $out
     * @param array<string, string> $signatures
     * @param array<string, true> $attrs The paths of the nodes with attributes.
     */
    private static function nodes(array $node, string $path, array &$out, array &$signatures, array &$attrs): void
    {
        if (!is_string($node['type'] ?? null)) {
            return;
        }
        $signatures[$path] = json_encode(self::stripPositions($node), JSON_THROW_ON_ERROR);
        $pos = $node['pos'] ?? null;
        $out[] = [

            'path' => $path,
            'startByte' => is_array($pos) && is_int($pos['startOffset'] ?? null) ? $pos['startOffset'] : 0,
            'endByte' => is_array($pos) && is_int($pos['endOffset'] ?? null) ? $pos['endOffset'] : 0,
            'type' => $node['type'],
            'tokens' => [],
        ];
        if (is_array($node['attrs'] ?? null) && $node['attrs'] !== []) {
            $attrs[$path] = true;
        }
        foreach (self::slotsForType($node['type']) as $slot) {
            $first = $slot[0][0];
            if ($first === '*') {
                self::slotNodes($node, $slot, 0, $path, $out, $signatures, $attrs);
            } elseif (is_array($node[$first] ?? null)) {
                self::slotNodes($node[$first], $slot, 1, $path . '/' . $slot[1][0], $out, $signatures, $attrs);
            }
        }
    }

    /**
     * The structural slots declared for a node type, as path parts and their escaped forms.
     *
     * @return list<array{list<string>, list<string>}>
     */
    private static function slotsForType(string $type): array
    {
        if (self::$slotPaths === null) {
            $file = dirname(__DIR__, 2) . '/spec/data/node-slots.json';
            $data = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $nodes = is_array($data) ? ($data['nodes'] ?? []) : [];
            $slots = [];
            foreach (is_array($nodes) ? $nodes : [] as $name => $paths) {
                if (!is_string($name) || !is_array($paths)) {
                    continue;
                }
                $slots[$name] = [];
                foreach (array_filter($paths, 'is_string') as $slot) {
                    $parts = explode('.', $slot);
                    $slots[$name][] = [$parts, array_map(self::escapePath(...), $parts)];
                }
            }
            self::$slotPaths = $slots;
        }

        return self::$slotPaths[$type] ?? [];
    }

    /**
     * Follow a declared node slot from part `$at`, including wildcard members.
     *
     * @param mixed $value
     * @param array{list<string>, list<string>} $slot
     * @param int $at
     * @param string $path
     * @param list<MappedNode> $out
     * @param array<string, string> $signatures
     * @param array<string, true> $attrs
     */
    private static function slotNodes(
        mixed $value,
        array $slot,
        int $at,
        string $path,
        array &$out,
        array &$signatures,
        array &$attrs,
    ): void {
        if (!is_array($value)) {
            return;
        }
        if (!isset($slot[0][$at])) {
            self::childNodes($value, $path, $out, $signatures, $attrs);

            return;
        }
        $part = $slot[0][$at];
        if ($part === '*') {
            foreach ($value as $key => $child) {
                self::slotNodes($child, $slot, $at + 1, $path . '/' . self::escapePath((string)$key), $out, $signatures, $attrs);
            }

            return;
        }
        self::slotNodes($value[$part] ?? null, $slot, $at + 1, $path . '/' . $slot[1][$at], $out, $signatures, $attrs);
    }

    private static function escapePath(string $part): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $part);
    }

    /**
     * @param array<mixed> $value
     * @param string $path
     * @param list<MappedNode> $out
     * @param array<string, string> $signatures
     * @param array<string, true> $attrs
     */
    private static function childNodes(array $value, string $path, array &$out, array &$signatures, array &$attrs): void
    {
        if (is_string($value['type'] ?? null)) {
            self::nodes($value, $path, $out, $signatures, $attrs);

            return;
        }
        foreach ($value as $key => $child) {
            if (is_array($child)) {
                self::childNodes($child, $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key), $out, $signatures, $attrs);
            }
        }
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function stripPositions(array $value): array
    {
        unset($value['pos']);
        if (is_array($value['data'] ?? null)) {
            unset($value['data']['carve.identity']);
            if ($value['data'] === []) {
                unset($value['data']);
            }
        }
        foreach ($value as &$part) {
            if (is_array($part)) {
                $part = self::stripPositions($part);
            }
        }

        return $value;
    }

    /**
     * @param string $source
     * @param array{from: int, to: int, insert: string} $change
     *
     * @return array{ast: array<string, mixed>, layout: array<string, mixed>, parsedBytes: int}|null
     */
    private function reparseParagraph(string $source, array $change): ?array
    {
        $old = $this->current['source'];
        $ast = $this->current['ast'];
        if (
            preg_match('/\A[\pL\pN\pM .,!?\n]*\z/u', $old) !== 1
            || preg_match('/\A[\pL\pN\pM .,!?]*\z/u', $change['insert']) !== 1
        ) {
            return null;
        }
        $blocks = $this->reusableBlocks($ast);
        if ($blocks === null) {
            return null;
        }
        foreach ($blocks as $index => $block) {
            $start = $block['start'];
            $end = $block['end'];
            if ($change['from'] < $start || $change['to'] > $end) {
                continue;
            }
            $length = $end - $start + strlen($change['insert']) - ($change['to'] - $change['from']);
            $fragment = substr($source, $start, $length);
            if (
                $fragment === '' || str_starts_with($fragment, ' ') || str_ends_with($fragment, ' ')
                || preg_match('/\A[\pL\pN\pM .,!?]*\z/u', $fragment) !== 1
            ) {
                return null;
            }
            $replacement = $this->singleParagraph($fragment, $this->options);
            if ($replacement === null) {
                return null;
            }
            $delta = strlen($fragment) - ($end - $start);
            $children = array_column($blocks, 'node');
            $children[$index] = self::shift($replacement, $start, $block['line'] - 1);
            foreach ($children as $following => $node) {
                if ($following > $index) {
                    $children[$following] = self::shift($node, $delta, 0);
                }
            }
            $ast['children'] = $children;
            $ast['srcByteLength'] = strlen($source);
            $layout = self::shiftLayout($this->current['layout'], $source, $index, $end, $delta);

            return ['ast' => $ast, 'layout' => $layout, 'parsedBytes' => strlen($fragment)];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $ast
     *
     * @return list<array{node: array<string, mixed>, start: int, end: int, line: int}>|null
     */
    private function reusableBlocks(array $ast): ?array
    {
        $children = $ast['children'] ?? null;
        if (!is_array($children) || !array_is_list($children) || count($children) < 2) {
            return null;
        }
        $blocks = [];
        foreach ($children as $node) {
            $block = self::reusableBlock($node);
            if ($block === null) {
                return null;
            }
            $blocks[] = $block;
        }

        return $blocks;
    }

    /**
     * @param mixed $node
     *
     * @return array{node: array<string, mixed>, start: int, end: int, line: int}|null
     */
    private static function reusableBlock(mixed $node): ?array
    {
        if (!is_array($node) || ($node['type'] ?? null) !== 'paragraph' || isset($node['attrs'])) {
            return null;
        }
        $pos = $node['pos'] ?? null;
        $inline = $node['children'] ?? null;
        if (
            !is_array($pos) || !is_int($pos['startOffset'] ?? null) || !is_int($pos['endOffset'] ?? null)
            || !is_int($pos['startLine'] ?? null) || $pos['startLine'] !== ($pos['endLine'] ?? null)
            || $pos['startColumn'] !== 1 || !is_array($inline)
        ) {
            return null;
        }
        foreach ($inline as $text) {
            if (!is_array($text) || ($text['type'] ?? null) !== 'text') {
                return null;
            }
        }

        return [
            'node' => $node,
            'start' => $pos['startOffset'],
            'end' => $pos['endOffset'],
            'line' => $pos['startLine'],
        ];
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     *
     * @return array<string, mixed>|null
     */
    private function singleParagraph(string $source, ?Options $options): ?array
    {
        $ast = json_decode(Engine::toJson($source, $options ?? []), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($ast) || !is_array($ast['children'] ?? null) || count($ast['children']) !== 1) {
            return null;
        }
        $node = $ast['children'][0] ?? null;

        return is_array($node) && ($node['type'] ?? null) === 'paragraph' ? $node : null;
    }

    /**
     * @param array<string, mixed> $layout
     * @param int $delta
     * @param int $oldEnd
     * @param int $index
     * @param string $source
     *
     * @return array<mixed>
     */
    private static function shiftLayout(array $layout, string $source, int $index, int $oldEnd, int $delta): array
    {
        $entries = $layout['nodes'] ?? null;
        if (!is_array($entries)) {
            return $layout;
        }
        foreach ($entries as &$entry) {
            if (!is_array($entry) || !is_int($entry['startByte'] ?? null) || !is_int($entry['endByte'] ?? null)) {
                continue;
            }
            if (($entry['path'] ?? null) === '/children/' . $index) {
                $entry['endByte'] += $delta;
            } elseif ($entry['startByte'] >= $oldEnd) {
                $entry['startByte'] += $delta;
                $entry['endByte'] += $delta;
            }
        }
        $layout['nodes'] = $entries;
        $layout['source'] = $source;

        return $layout;
    }

    /**
     * @param array<mixed> $node
     * @param int $bytes
     * @param int $lines
     *
     * @return array<mixed>
     */
    private static function shift(array $node, int $bytes, int $lines): array
    {
        $pos = $node['pos'] ?? null;
        if (
            is_array($pos) && is_int($pos['startOffset'] ?? null) && is_int($pos['endOffset'] ?? null)
            && is_int($pos['startLine'] ?? null) && is_int($pos['endLine'] ?? null)
        ) {
            $pos['startOffset'] += $bytes;
            $pos['endOffset'] += $bytes;
            $pos['startLine'] += $lines;
            $pos['endLine'] += $lines;
            $node['pos'] = $pos;
        }
        $children = $node['children'] ?? null;
        if (is_array($children)) {
            foreach ($children as $key => $child) {
                if (is_array($child)) {
                    $children[$key] = self::shift($child, $bytes, $lines);
                }
            }
            $node['children'] = $children;
        }

        return $node;
    }

    private function validUtf8(string $source): void
    {
        if (preg_match('//u', $source) !== 1) {
            throw new EditorChangeError('Editor source must be valid UTF-8.');
        }
    }
}

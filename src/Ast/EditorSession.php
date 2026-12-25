<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Options;
use function count;
use function is_array;
use function is_string;
use function ord;
use function strlen;

/**
 * Source-authoritative UTF-8 editor state. Edit ranges are byte offsets. Host node ids (C2-A-227) follow uniquely
 * matched nodes across reparses; parsing alone does not generate them.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 */
final class EditorSession
{
    private EditorSnapshot $current;

    /**
     * The nodes of the current tree by path.
     */
    private EditorTreeMap $map;

    /**
     * Session ID by path in the current tree.
     *
     * @var array<string, string>
     */
    private array $ids = [];

    /**
     * Session ID of each node of the current tree, in walk order.
     *
     * @var list<\MarkupCarve\Carve\Ast\EditorNodeId>
     */
    private array $identity = [];

    /**
     * Node signature by path in the current tree.
     *
     * @var array<string, string>
     */
    private array $signatures = [];

    private int $nextId = 0;

    private readonly EditorParagraphReuse $reuse;

    private readonly bool $hostIds;

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Options|null $options
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $priorTree A tree of the same source whose host node ids
     *   the session carries.
     */
    public function __construct(string $source, private readonly ?Options $options = null, private readonly ?Document $priorTree = null)
    {
        $this->validUtf8($source);
        if ($priorTree !== null) {
            Carve::validateTree(
                $priorTree,
                $options === null || $options->extensions === [] ? null : new Options(extensions: $options->extensions),
            );
        }
        // Snapshots come from parses, so a node id can only come from the prior tree.
        $this->hostIds = $priorTree !== null && EditorHostIds::holds(EditorTreeMap::of($priorTree));
        $this->reuse = new EditorParagraphReuse($options);
        $this->current = $this->build($source, 0, null);
    }

    public function snapshot(): EditorSnapshot
    {
        return $this->current;
    }

    /**
     * Apply sorted, non-overlapping changes in the previous snapshot.
     *
     * @param array<\MarkupCarve\Carve\Ast\EditorChange> $changes In source order, not overlapping; anything else is refused.
     *
     * @throws \MarkupCarve\Carve\Ast\EditorChangeError
     */
    public function update(array $changes): EditorSnapshot
    {
        if (!array_is_list($changes)) {
            throw new EditorChangeError('Editor changes must be a list.');
        }
        $before = $this->current;
        $oldIds = $this->ids;
        $source = $this->applied($before->source, $changes);
        $fast = count($changes) === 1 ? $this->reuse->reparse($before, $source, $changes[0]) : null;
        $next = $this->build($source, $before->revision + 1, $fast, $changes);
        $newIds = $this->ids;
        $changed = [];
        foreach (array_unique([...array_keys($oldIds), ...array_keys($newIds)]) as $path) {
            if (($oldIds[$path] ?? null) !== ($newIds[$path] ?? null)) {
                $changed[] = (string)$path;
            }
        }
        $this->current = $next->withChangedPaths($changed);

        return $this->current;
    }

    /**
     * The source with the changes applied, after checking each one.
     *
     * @phpstan-assert list<\MarkupCarve\Carve\Ast\EditorChange> $changes
     *
     * @param string $old
     * @param list<\MarkupCarve\Carve\Ast\EditorChange|DecodedValue> $changes
     *
     * @throws \MarkupCarve\Carve\Ast\EditorChangeError
     */
    private function applied(string $old, array $changes): string
    {
        $cursor = 0;
        $parts = [];
        foreach ($changes as $change) {
            if (!$change instanceof EditorChange) {
                throw new EditorChangeError('An editor change must be an EditorChange.');
            }
            if ($change->from < $cursor || $change->to < $change->from || $change->to > strlen($old)) {
                throw new EditorChangeError('Invalid or overlapping editor change.');
            }
            foreach ([$change->from, $change->to] as $at) {
                if ($at < strlen($old) && (ord($old[$at]) & 0xc0) === 0x80) {
                    throw new EditorChangeError('Editor change splits a UTF-8 scalar.');
                }
            }
            $this->validUtf8($change->insert);
            $parts[] = substr($old, $cursor, $change->from - $cursor);
            $parts[] = $change->insert;
            $cursor = $change->to;
        }
        $parts[] = substr($old, $cursor);

        return implode('', $parts);
    }

    /**
     * @param string $source
     * @param int $revision
     * @param \MarkupCarve\Carve\Ast\EditorReparse|null $fast
     * @param list<\MarkupCarve\Carve\Ast\EditorChange> $changes
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function build(string $source, int $revision, ?EditorReparse $fast, array $changes = []): EditorSnapshot
    {
        $reused = $fast !== null;
        if ($fast === null) {
            $parsed = Carve::parseWithLayout($source, $this->options);
            $fast = new EditorReparse($parsed->tree, $parsed->layout, strlen($source));
        }
        $tree = $fast->tree;
        if (
            $revision === 0 && $this->priorTree !== null
            && self::sourceShape(self::decoded($this->priorTree)) !== self::sourceShape(self::decoded($tree))
        ) {
            throw new CarveOptionError('priorTree', 'does not describe the editor source');
        }
        $map = EditorTreeMap::of($tree);
        $nodes = [];
        $signatures = [];
        $attrs = [];
        foreach ($map->nodes as $path => $node) {
            $path = (string)$path;
            $signatures[$path] = EditorTreeMap::signature($node);
            $pos = property_exists($node, 'pos') ? $node->pos : null;
            $nodes[] = $pos instanceof Position
                ? new EditorNode($path, $pos->startOffset, $pos->endOffset, $node->type())
                : new EditorNode($path, 0, 0, $node->type());
            if (EditorTreeMap::hasAttributes($node)) {
                $attrs[$path] = $node instanceof InlineContent;
            }
        }
        $nodes = EditorTokens::add($nodes, $attrs, $source);
        $identity = $this->identityFor($nodes, $signatures, $revision === 0 ? [] : $this->current->nodes, $changes);
        $prior = $revision === 0 ? $this->priorTree : $this->current->tree;
        if ($prior !== null && $this->hostIds) {
            $carried = EditorHostIds::carry(
                $tree,
                $map,
                $prior,
                $revision === 0 ? EditorTreeMap::of($prior) : $this->map,
                $revision === 0 ? $identity : $this->identity,
                $identity,
                $changes,
                $this->options,
            );
            if ($carried !== $tree) {
                $tree = $carried;
                $map = EditorTreeMap::of($tree);
            }
        }
        $this->map = $map;
        $this->identity = $identity;

        return new EditorSnapshot(
            $source,
            $revision,
            $tree,
            $fast->layout,
            $nodes,
            $fast->parsedBytes,
            $reused,
        );
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\EditorNode> $nodes
     * @param array<string, string> $signatures
     * @param list<\MarkupCarve\Carve\Ast\EditorNode> $previousNodes
     * @param list<\MarkupCarve\Carve\Ast\EditorChange> $changes
     *
     * @return list<\MarkupCarve\Carve\Ast\EditorNodeId>
     */
    private function identityFor(array $nodes, array $signatures, array $previousNodes, array $changes): array
    {
        $previousByRange = [];
        foreach ($previousNodes as $old) {
            if ($old->path === '') {
                continue;
            }
            $range = $this->shiftedRange($old->startOffset, $old->endOffset, $changes);
            if ($range !== null) {
                $signature = $this->signatures[$old->path] ?? '';
                $previousByRange[$signature . ':' . $range[0] . ':' . $range[1]][] = $old->path;
            }
        }
        $identity = [];
        $ids = [];
        $usedIds = [];
        foreach ($nodes as $node) {
            $path = $node->path;
            $id = $path === '' ? ($this->ids[$path] ?? null) : null;
            $candidates = $previousByRange[$signatures[$path] . ':' . $node->startOffset . ':' . $node->endOffset] ?? [];
            if ($id === null && count($candidates) === 1) {
                $id = $this->ids[$candidates[0]] ?? null;
            }
            if ($id === null || isset($usedIds[$id])) {
                $id = 'n' . ++$this->nextId;
            }
            $usedIds[$id] = true;
            $identity[] = new EditorNodeId($id, $path);
            $ids[$path] = $id;
        }
        $this->ids = $ids;
        $this->signatures = $signatures;

        return $identity;
    }

    /**
     * @param int $start
     * @param int $end
     * @param list<\MarkupCarve\Carve\Ast\EditorChange> $changes
     *
     * @return array{int, int}|null
     */
    private function shiftedRange(int $start, int $end, array $changes): ?array
    {
        $delta = 0;
        foreach ($changes as $change) {
            if (
                ($change->from < $end && $change->to > $start)
                || ($change->from === $change->to && $change->from > $start && $change->from < $end)
            ) {
                return null;
            }
            if ($change->to <= $start) {
                $delta += strlen($change->insert) - ($change->to - $change->from);
            }
        }

        return [$start + $delta, $end + $delta];
    }

    /**
     * The tree's JSON, decoded once to compare a prior tree with the session's source.
     *
     * @return array<array-key, DecodedValue>
     */
    private static function decoded(Document $tree): array
    {
        $decoded = DeepJson::decode(Carve::encodeTree($tree), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The authored node fields that must match the editor source before host IDs may transfer.
     *
     * @param array<array-key, DecodedValue> $node
     * @param bool $nodes
     *
     * @return array<array-key, DecodedValue>
     */
    private static function sourceShape(array $node, bool $nodes = true): array
    {
        foreach (['pos', 'data', 'metadata', 'extensions', 'srcByteLength', 'stages'] as $field) {
            unset($node[$field]);
        }
        $isNode = $nodes && is_string($node['type'] ?? null);
        if ($isNode) {
            unset($node['id']);
        }
        foreach ($node as $key => $part) {
            if (is_array($part)) {
                $node[$key] = self::sourceShape($part, $nodes && !($isNode && $key === 'attrs'));
            }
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

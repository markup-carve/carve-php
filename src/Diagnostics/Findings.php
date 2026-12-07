<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Placement;
use SplObjectStorage;

/**
 * The parse findings of one parse. Each is noted with the node it is about; pointers are found once, at the end.
 *
 * @internal
 */
final class Findings
{
    /**
     * @var array<array{0: string, 1: \MarkupCarve\Carve\Node|null, 2: string|null, 3: int, 4: int, 5: string|null}>
     */
    private array $notes = [];

    /**
     * @param string $code A code of the catalog (`lint-rules.json`).
     * @param \MarkupCarve\Carve\Node|null $node Null for the document.
     * @param string|null $file The id of the included file the range counts in.
     * @param int $start The range when it is not that of the node.
     * @param int $end
     * @param string|null $message A message with its slots filled; the catalog text otherwise.
     *
     * @return void
     */
    public function add(string $code, ?Node $node, ?string $file = null, int $start = -1, int $end = -1, ?string $message = null): void
    {
        $this->notes[] = [$code, $node, $file, $start, $end, $message];
    }

    public function count(): int
    {
        return count($this->notes);
    }

    public function merge(self $other, ?string $file): void
    {
        foreach ($other->notes as [$code, $node, $oldFile, $start, $end, $message]) {
            $this->notes[] = [$code, $node, $oldFile ?? $file, $start, $end, $message];
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function finish(Node $doc): array
    {
        if ($this->notes === []) {
            return [];
        }
        $paths = self::paths($doc);
        $chains = null;
        $out = [];
        foreach ($this->notes as [$code, $node, $file, $start, $end, $message]) {
            [$severity, $channel] = Tables::DIAGNOSTICS[$code];
            $node = $node === null ? null : Placement::standIn($node);
            if ($start < 0 && $node !== null && $node->start >= 0) {
                $start = $node->start;
                $end = $node->end;
            }
            $path = $node === null ? '' : ($paths[$node] ?? null);
            $includedBy = null;
            if ($file !== null && $node !== null) {
                $chains ??= self::chains($doc);
                $includedBy = $chains[$node] ?? null;
            }
            $out[] = new Diagnostic(
                $code,
                $severity,
                $channel,
                $message ?? Message::fill($code),
                $path,
                $start,
                $end,
                $file,
                includedBy: $includedBy,
            );
        }

        return $out;
    }

    /**
     * C2-T-020: the include sites from the top-level document inward of every node inside an expanded include.
     *
     * @param \MarkupCarve\Carve\Node $doc
     *
     * @return \SplObjectStorage<\MarkupCarve\Carve\Node, array<array{file?: string, range: array{startOffset: int, endOffset: int}}>>
     */
    public static function chains(Node $doc): SplObjectStorage
    {
        /** @var \SplObjectStorage<\MarkupCarve\Carve\Node, array<array{file?: string, range: array{startOffset: int, endOffset: int}}>> $chains */
        $chains = new SplObjectStorage();
        $stack = [[$doc, []]];
        while ($stack !== []) {
            [$node, $chain] = array_pop($stack);
            if ($chain !== []) {
                $chains[$node] = $chain;
            }
            $inner = $chain;
            if ($node->type === 'include') {
                $inner[] = self::site($node->file, $node->start, $node->end);
            }
            foreach ($node->children ?? [] as $child) {
                $stack[] = [$child, $inner];
            }
            foreach ($node->f as $value) {
                if ($value instanceof Node) {
                    $stack[] = [$value, $chain];
                } elseif (is_array($value) && $value !== [] && array_is_list($value)) {
                    foreach ($value as $item) {
                        if ($item instanceof Node) {
                            $stack[] = [$item, $chain];
                        }
                    }
                }
            }
        }

        return $chains;
    }

    /**
     * One include site of `includedBy`: the file the include node is in, absent for the top-level document, and its range.
     *
     * @return array{file?: string, range: array{startOffset: int, endOffset: int}}
     */
    public static function site(?string $file, int $start, int $end): array
    {
        $range = ['startOffset' => $start, 'endOffset' => $end];

        return $file === null ? ['range' => $range] : ['file' => $file, 'range' => $range];
    }

    /**
     * The pointer of every node, in one walk over every node slot.
     *
     * @param \MarkupCarve\Carve\Node $doc
     *
     * @return \SplObjectStorage<\MarkupCarve\Carve\Node, string>
     */
    public static function paths(Node $doc): SplObjectStorage
    {
        /** @var \SplObjectStorage<\MarkupCarve\Carve\Node, string> $paths */
        $paths = new SplObjectStorage();
        $placed = isset($doc->layout[Placement::PLACED]);
        $stack = [[$doc, '']];
        while ($stack !== []) {
            [$node, $path] = array_pop($stack);
            $paths[$node] = $path;
            if (!$placed) {
                foreach ($node->children ?? [] as $i => $child) {
                    $stack[] = [$child, $path . '/children/' . $i];
                }
            } elseif ($node->children !== null && $node->children !== []) {
                self::pushPathList($node->children, $path . '/children', $stack);
            }
            foreach ($node->f as $key => $value) {
                self::pushPathValues($value, $path . '/' . $key, $stack, $placed);
            }
        }

        return $paths;
    }

    /**
     * @param mixed $value
     * @param string $path
     * @param array<array{0: \MarkupCarve\Carve\Node, 1: string}> $stack
     * @param bool $placed Whether a list may hold nodes placed in place of a snippet use.
     */
    private static function pushPathValues(mixed $value, string $path, array &$stack, bool $placed): void
    {
        if ($value instanceof Node) {
            $stack[] = [$value, $path];

            return;
        }
        if (!is_array($value)) {
            return;
        }
        if ($placed && $value !== [] && array_is_list($value) && $value[0] instanceof Node) {
            self::pushPathList($value, $path, $stack);

            return;
        }
        foreach ($value as $key => $item) {
            if ($item instanceof Node || is_array($item)) {
                self::pushPathValues($item, $path . '/' . $key, $stack, $placed);
            }
        }
    }

    /**
     * C2-A-173: a list counted as authored, where the nodes placed in place of one snippet use take one index.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param string $path
     * @param array<array{0: \MarkupCarve\Carve\Node, 1: string}> $stack
     */
    private static function pushPathList(array $list, string $path, array &$stack): void
    {
        $at = -1;
        $last = null;
        foreach ($list as $node) {
            $replaced = $node->replacesUse;
            if ($replaced === null || $replaced !== $last) {
                $at++;
                if ($replaced !== null) {
                    // The use itself left the tree; a finding on a node that stands for it is placed at its index.
                    $stack[] = [$replaced, $path . '/' . $at];
                }
            }
            $last = $replaced;
            $stack[] = [$node, $path . '/' . $at];
        }
    }
}

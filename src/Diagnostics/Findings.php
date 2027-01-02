<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Placement;
use SplObjectStorage;
use function count;
use function is_array;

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

    /**
     * Drops the notes after the first `$count`.
     */
    public function rewind(int $count): void
    {
        array_splice($this->notes, $count);
    }

    /**
     * @param self $other
     * @param string|null $file
     * @param int $offset Where the source of `$other` starts in the file (C2-N-020).
     */
    public function merge(self $other, ?string $file, int $offset = 0): void
    {
        foreach ($other->notes as [$code, $node, $oldFile, $start, $end, $message]) {
            if ($start >= 0) {
                $start += $offset;
                $end += $offset;
            }
            $this->notes[] = [$code, $node, $oldFile ?? $file, $start, $end, $message];
        }
    }

    /**
     * C2-N-086: a block of the file that the section left out reports nothing.
     *
     * @param self $other
     * @param string $file
     * @param \MarkupCarve\Carve\Node $include The include that holds the selected blocks.
     * @param int $offset
     */
    public function mergeWithin(self $other, string $file, Node $include, int $offset): void
    {
        if ($other->notes === []) {
            return;
        }
        $held = self::paths($include);
        foreach ($other->notes as $at => [, $node]) {
            if ($node !== null && !isset($held[$node])) {
                unset($other->notes[$at]);
            }
        }
        $this->merge($other, $file, $offset);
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
        $sites = new NodeIncludeChains();
        $chains = null;
        $out = [];
        foreach ($this->notes as [$code, $node, $file, $start, $end, $message]) {
            [$severity, $channel] = Tables::DIAGNOSTICS[$code];
            $node = $node === null ? null : (new Placement())->standIn($node);
            if ($start < 0 && $node !== null && $node->start >= 0) {
                $start = $node->start;
                $end = $node->end;
            }
            $path = $node === null ? '' : ($paths[$node] ?? null);
            $includedBy = null;
            if ($file !== null && $node !== null) {
                $chains ??= $sites->of($doc);
                // C2-T-020: an entry keeps its include sites where a transform rebuilt its node or took it out of the view.
                $includedBy = $chains[$node] ?? $sites->kept($doc, $node);
            }
            $out[] = new Diagnostic(
                new RecordCode(
                    $code,
                ),
                Severity::from($severity),
                Channel::from($channel),
                $message ?? Message::fill($code),
                $path,
                (new OffsetRange())($start, $end),
                $file,
                includedBy: $includedBy,
            );
        }

        return $out;
    }

    /**
     * One include site of `includedBy`: the file the include node is in, absent for the top-level document, and its range.
     */
    public static function site(?string $file, int $start, int $end): IncludeSite
    {
        return new IncludeSite($file, (new OffsetRange())($start, $end));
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
            if ($placed && $node->children !== null) {
                self::pushPathValues($node->children, $path . '/children', $stack, true);
            } else {
                foreach ($node->children ?? [] as $i => $child) {
                    $stack[] = [$child, $path . '/children/' . $i];
                }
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
            // C2-A-173: a list walked as authored. The nodes placed in place of one snippet use take one index, which
            // goes to the use; a finding on a placed node is located at the authored node it stands for.
            $at = 0;
            $last = null;
            foreach ($value as $node) {
                $replaced = $node instanceof Node ? $node->layout[Placement::REPLACES] ?? null : null;
                if (!$replaced instanceof Node) {
                    if ($node instanceof Node) {
                        $stack[] = [$node, $path . '/' . $at];
                    }
                    $at++;
                } elseif ($replaced !== $last) {
                    $stack[] = [$replaced, $path . '/' . $at++];
                }
                $last = $replaced;
            }

            return;
        }
        foreach ($value as $key => $item) {
            if ($item instanceof Node || is_array($item)) {
                self::pushPathValues($item, $path . '/' . $key, $stack, $placed);
            }
        }
    }
}

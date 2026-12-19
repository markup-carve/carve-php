<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-W-125 case five: the brackets of link text without a partner there, which the rounds write bare in their first
 * round only (carve-js `loneLinkBrackets`, `linkFallback`).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class LinkFallback
{
    /**
     * The scan of each link's text by link path, so a nested link is read once and not again for every link around it.
     *
     * @var array<string, array{open: array<int, array{string, int}|int>, size: int, lone: array<int, array{string, int}>, loneCount: int}>
     */
    private array $linkScans = [];

    public function __construct(private NodeRead $read)
    {
    }

    /**
     * The lone brackets of every link's text in `$node`, by text path: closers without an opener before them, then
     * openers left open. A nested link bounds no pairs (carve#6544): its brackets stand only as counts in the link
     * around it, and it takes its own lone brackets. Second, the text paths that hold them, by link path.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return array{array<string, array<int, true>>, array<string, array<string, true>>}
     */
    public function positions(Node $node): array
    {
        $out = [];
        $links = [];
        $this->linkScans = [];
        $this->walk($node, '', $out, $links);
        $this->linkScans = [];

        return [$out, $links];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, array<int, true>> $out
     * @param array<string, array<string, true>> $links
     */
    private function walk(Node $node, string $path, array &$out, array &$links): void
    {
        if ($node instanceof Link) {
            $scan = $this->linkScan($node, $path);
            foreach ([...$scan['lone'], ...$scan['open']] as $place) {
                if (is_array($place)) {
                    $out[$place[0]][$place[1]] = true;
                    $links[$path][$place[0]] = true;
                }
            }
        }
        foreach ($this->written($node, $path) as $at => $child) {
            $this->walk($child, (string)$at, $out, $links);
        }
    }

    /**
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $nodes The nodes by path.
     * @param array{open: array<int, array{string, int}|int>, size: int, lone: array<int, array{string, int}>, loneCount: int} $scan
     */
    private function scan(array $nodes, array &$scan): void
    {
        foreach ($nodes as $at => $node) {
            $at = (string)$at;
            $type = $this->read->kind($node);
            if ($type === NodeType::Text) {
                $this->scanText($at, $this->read->value($node), $scan);
            } elseif ($type === NodeType::Link) {
                $inner = $this->linkScan($node, $at);
                $scan['loneCount'] += max(0, $inner['loneCount'] - $scan['size']);
                self::pop($scan, $inner['loneCount']);
                if ($inner['size'] > 0) {
                    $top = array_key_last($scan['open']);
                    if ($top !== null && is_int($scan['open'][$top])) {
                        $scan['open'][$top] += $inner['size'];
                    } else {
                        $scan['open'][] = $inner['size'];
                    }
                    $scan['size'] += $inner['size'];
                }
            } elseif ($type !== NodeType::CitationGroup) {
                $this->scan($this->written($node, $at), $scan);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $link
     * @param string $path
     *
     * @return array{open: array<int, array{string, int}|int>, size: int, lone: array<int, array{string, int}>, loneCount: int}
     */
    private function linkScan(Node $link, string $path): array
    {
        if (!isset($this->linkScans[$path])) {
            $scan = ['open' => [], 'size' => 0, 'lone' => [], 'loneCount' => 0];
            $this->scan($this->written($link, $path), $scan);
            $this->linkScans[$path] = $scan;
        }

        return $this->linkScans[$path];
    }

    /**
     * @param string $at
     * @param string $value
     * @param array{open: array<int, array{string, int}|int>, size: int, lone: array<int, array{string, int}>, loneCount: int} $scan
     */
    private function scanText(string $at, string $value, array &$scan): void
    {
        $length = strlen($value);
        $brackets = Atom::OPEN . Atom::CLOSE;
        for ($i = strcspn($value, $brackets); $i < $length; $i += 1 + strcspn($value, $brackets, $i + 1)) {
            if ($value[$i] === Atom::OPEN) {
                $scan['open'][] = [$at, $i];
                $scan['size']++;
            } elseif ($scan['size'] > 0) {
                self::pop($scan, 1);
            } else {
                $scan['lone'][] = [$at, $i];
                $scan['loneCount']++;
            }
        }
    }

    /**
     * @param array{open: array<int, array{string, int}|int>, size: int, lone: array<int, array{string, int}>, loneCount: int} $scan
     * @param int $count
     */
    private static function pop(array &$scan, int $count): void
    {
        $left = min($count, $scan['size']);
        $scan['size'] -= $left;
        while ($left > 0) {
            $top = (int)array_key_last($scan['open']);
            $item = $scan['open'][$top];
            if (!is_int($item) || $item <= $left) {
                array_pop($scan['open']);
                $left -= is_int($item) ? $item : 1;
            } else {
                $scan['open'][$top] = $item - $left;
                $left = 0;
            }
        }
    }

    /**
     * The inline content of `$node` at `$path` in written order, by path; a ruby gives each base, then its annotation
     * (C2-A-175, carve-js `writtenInlines`).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function written(Node $node, string $path): array
    {
        if (!$node instanceof Ruby) {
            return self::listed($this->read->childList($node), $path . '/children/');
        }
        $nodes = [];
        $pairs = $this->read->step($node, 'pairs');
        foreach (is_array($pairs) ? $pairs : [] as $k => $pair) {
            if ($pair instanceof Node) {
                $nodes += self::listed($this->read->step($pair, 'base') ?? [], "{$path}/pairs/{$k}/base/");
                $nodes += self::listed($this->read->step($pair, 'annotation') ?? [], "{$path}/pairs/{$k}/annotation/");
            }
        }

        return $nodes;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $list A list of nodes; a single node gives none.
     * @param string $prefix
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private static function listed(Node|array $list, string $prefix): array
    {
        $nodes = [];
        foreach (is_array($list) ? $list : [] as $index => $child) {
            if ($child instanceof Node) {
                $nodes[$prefix . $index] = $child;
            }
        }

        return $nodes;
    }
}

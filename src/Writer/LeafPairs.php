<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * The leaves of a tree beside those that its source reads as.
 *
 * @internal
 */
final readonly class LeafPairs
{
    /**
     * @var array<string, \MarkupCarve\Carve\Writer\WrittenLeaf>|null
     */
    private ?array $paired;

    /**
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $leaves The leaves of the tree by path.
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $read The leaves of `$source`.
     * @param \MarkupCarve\Carve\Ast\Node\Document $source
     * @param bool $isJoined Whether all leaves stand as one, as where the blocks of the two do not match.
     */
    public function __construct(private array $leaves, private array $read, Document $source, bool $isJoined = false)
    {
        $this->paired = $isJoined ? null : $this->pairedIn($source);
    }

    /**
     * Whether a loss split a leaf or joined two. Then all leaves stand as one.
     */
    public function isJoined(): bool
    {
        return $this->paired === null;
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Writer\WrittenLeaf, \MarkupCarve\Carve\Writer\WrittenLeaf}> Each leaf of the
     *     tree with the one read, by path. The joined ones stand at an empty path.
     */
    public function all(): array
    {
        if ($this->paired === null) {
            return ['' => [$this->joined($this->leaves), $this->joined($this->read)]];
        }
        $pairs = [];
        foreach ($this->leaves as $path => $leaf) {
            $pairs[$path] = [$leaf, $this->paired[$path]];
        }

        return $pairs;
    }

    /**
     * The leaf of `$source` for each of the tree by path, or null where they do not match. A block can read back at its
     * place as one without a leaf, as a paragraph with a comment alone does.
     *
     * @return array<string, \MarkupCarve\Carve\Writer\WrittenLeaf>|null
     */
    private function pairedIn(Document $source): ?array
    {
        $read = $this->read;
        if (count($this->leaves) === count($read)) {
            return array_combine(array_keys($this->leaves), $read);
        }
        if (array_diff_key($read, $this->leaves) !== []) {
            return null;
        }
        $nodes = new NodeRead();
        foreach (array_diff_key($this->leaves, $read) as $path => $leaf) {
            if ($nodes->at($source, substr($path, 0, (int)strrpos($path, '/'))) === null) {
                return null;
            }
            $read[$path] = new WrittenLeaf();
        }

        return $read;
    }

    /**
     * All of `$leaves` as one.
     *
     * @param array<\MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     */
    private function joined(array $leaves): WrittenLeaf
    {
        $all = new WrittenLeaf();
        foreach ($leaves as $leaf) {
            $all->nodes += $leaf->nodes;
            $all->spanPaths += $leaf->spanPaths;
            $all->lists += $leaf->lists;
            $all->sourced += $leaf->sourced;
            foreach ($leaf->extensions as $name => $paths) {
                $all->extensions[$name] = ($all->extensions[$name] ?? []) + $paths;
            }
            array_push($all->spans, ...$leaf->spans);
            array_push($all->lost, ...$leaf->lost);
            $all->kept .= $leaf->kept . "\n";
        }

        return $all;
    }
}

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
        // Adding to a list of `$all` for each leaf would copy it each time.
        $all->nodes = array_merge(...array_column($leaves, 'nodes'));
        $all->spanPaths = array_merge(...array_column($leaves, 'spanPaths'));
        $all->cited = array_merge(...array_column($leaves, 'cited'));
        $all->citedPaths = array_merge(...array_column($leaves, 'citedPaths'));
        $all->lists = array_merge(...array_column($leaves, 'lists'));
        $all->spans = array_merge(...array_column($leaves, 'spans'));
        $all->lost = array_merge(...array_column($leaves, 'lost'));
        $all->kept = implode("\n", array_column($leaves, 'kept')) . "\n";
        $extensions = [];
        foreach (array_column($leaves, 'extensions') as $names) {
            foreach ($names as $name => $paths) {
                foreach ($paths as $path => $extension) {
                    $extensions[$name][$path] = $extension;
                }
            }
        }
        $all->extensions = $extensions;

        return $all;
    }
}

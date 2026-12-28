<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * The trees of the repair parses a writer keeps (carve-js `ParseCache` in write-check.ts). `sources` decides what a
 * parse is charged (C2-W-133); the trees only spare a parse, and `kept` is shared with a cache made for a trial test.
 *
 * @internal
 */
final class ParseCache
{
    /**
     * @var int A longer source is charged at each parse.
     */
    public const MAX_KEPT_SOURCE = 8192;

    /**
     * @var int The passes of one repair write the sources of earlier passes again; the trees kept for them are bounded
     *     by count and by characters, past the last two.
     */
    private const RECENT_TREES = 16;

    /**
     * @var int A tree takes over a hundred bytes per character of a dense source, and a hit only spares a parse that is
     *     charged either way, so few long ones are kept.
     */
    private const RECENT_CHARS = 200_000;

    /**
     * @var int The characters of the sources whose trees the cache keeps on first sight; the blocks it reuses are short.
     */
    private const MAX_TREE_CHARS = 16_384;

    /**
     * @var array<string, bool> The short sources parsed so far: true where a further parse is not charged.
     */
    public array $sources = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Writer\Check\Node> The trees of the uncharged sources that were read.
     */
    public array $trees = [];

    public int $treeChars = 0;

    /**
     * @var list<array{string, \MarkupCarve\Carve\Ast\Node\Document}> Without their views, which take as much again.
     */
    private array $recent = [];

    public KeptTrees $kept;

    public function __construct(?KeptTrees $kept = null)
    {
        $this->kept = $kept ?? new KeptTrees();
    }

    /**
     * A repeated source keeps its tree from its second parse on, so each source is parsed uncounted at most once, which
     * is no longer than its counted first parse (carve-js `remember`). `parsed` is null where a replayed pass stands in for
     * the parse: the tree is then made when it is first read.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $parsed
     * @param bool $repeated
     */
    public function remember(string $source, ?Node $parsed, bool $repeated): void
    {
        if (!$repeated && count($this->sources) >= 128) {
            $this->sources = [];
            $this->trees = [];
            $this->treeChars = 0;
        }
        $kept = $repeated || $this->treeChars + strlen($source) <= self::MAX_TREE_CHARS;
        if ($kept) {
            $this->treeChars += strlen($source);
        }
        $this->sources[$source] = $kept;
        if ($kept && $parsed !== null) {
            $this->trees[$source] = $parsed;
        }
    }

    public function rememberRecent(string $source, Document $parsed): void
    {
        array_unshift($this->recent, [$source, $parsed]);
        $chars = 0;
        $keep = 0;
        foreach ($this->recent as [$known]) {
            $chars += strlen($known);
            if ($keep >= self::RECENT_TREES || ($keep >= 2 && $chars > self::RECENT_CHARS)) {
                break;
            }
            $keep++;
        }
        $this->recent = array_slice($this->recent, 0, $keep);
    }

    public function recentTree(string $source): ?Document
    {
        foreach ($this->recent as [$known, $tree]) {
            if ($known === $source) {
                return $tree;
            }
        }

        return null;
    }
}

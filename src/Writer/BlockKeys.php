<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use WeakMap;

/**
 * A key for the characters of each block, null past the bounds of a `CharacterRun`. The blocks of a quote get their keys
 * together with it, so a chain of quotes is read once and not again for each of them.
 *
 * @internal
 */
final class BlockKeys
{
    /**
     * The key of each block, empty past the bounds: a `WeakMap` takes a null for a missing key.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private WeakMap $keys;

    public function __construct(private readonly NodeRead $read)
    {
        $this->keys = new WeakMap();
    }

    public function of(Node $block): ?string
    {
        if (!isset($this->keys[$block])) {
            $this->keyed($block);
        }

        return $this->keys[$block] === '' ? null : $this->keys[$block];
    }

    private function keyed(Node $block): ?RunSpelling
    {
        $spelling = $block instanceof BlockQuote ? $this->quote($block) : $this->run($block);
        $this->keys[$block] = $spelling?->digest() ?? '';

        return $spelling;
    }

    private function run(Node $node): ?RunSpelling
    {
        $run = (new CharacterRun($this->read))->add([$node], '');

        return $run->full ? null : RunSpelling::of($run);
    }

    /**
     * What `CharacterRun` gives for a quote, from the runs of its blocks.
     */
    private function quote(BlockQuote $quote): ?RunSpelling
    {
        $parts = [];
        foreach ($this->read->childList($quote) as $child) {
            $parts[] = $this->keyed($child);
        }
        if ($quote->caption !== null) {
            $parts[] = $this->run($quote->caption);
        }

        return RunSpelling::wrapped($parts);
    }
}

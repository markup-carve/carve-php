<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use WeakMap;

/**
 * A key for the characters of each block, null past the bounds of a `CharacterRun`. The blocks of a quote are spelled
 * together with it, so a chain of quotes is read once and not again for each of them.
 *
 * @internal
 */
final class BlockKeys
{
    /**
     * The keys that were asked for, empty past the bounds: a `WeakMap` takes a null for a missing key.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private WeakMap $keys;

    /**
     * The blocks within the bounds that stand in a quote.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Writer\RunSpan>
     */
    private WeakMap $spans;

    public function __construct(private readonly NodeRead $read)
    {
        $this->keys = new WeakMap();
        $this->spans = new WeakMap();
    }

    public function of(Node $block): ?string
    {
        $this->keys[$block] ??= $this->key($block);

        return $this->keys[$block] === '' ? null : $this->keys[$block];
    }

    private function key(Node $block): string
    {
        $span = $this->spans[$block] ?? null;
        if ($span !== null) {
            return $span->digest();
        }
        $to = new RunSpelling();

        return $this->spell($block, $to, CharacterRun::MAX_LENGTH) ? (new RunSpan($to, [0, 0, 0], $to->end()))->digest() : '';
    }

    /**
     * Whether `$to` stays within `$limit` with `$block` at its end. If not, a quote around it has no key.
     */
    private function spell(Node $block, RunSpelling $to, int $limit): bool
    {
        return ($block instanceof BlockQuote ? $this->quote($block, $to, $limit) : $this->run($block, $to))
            && $to->length() <= $limit;
    }

    private function run(Node $node, RunSpelling $to): bool
    {
        $run = (new CharacterRun($this->read))->add([$node], '');
        if (!$run->full) {
            $to->append($run);
        }

        return !$run->full;
    }

    /**
     * What `CharacterRun` gives for a quote, from the runs of its blocks. Past the limit, the blocks that are left wait
     * until their own keys are asked for.
     */
    private function quote(BlockQuote $quote, RunSpelling $to, int $limit): bool
    {
        $to->appendMark(CharacterRun::WRAPPER_START);
        foreach ($this->read->childList($quote) as $child) {
            if (!$this->child($child, $to, $limit)) {
                return false;
            }
        }
        if ($quote->caption !== null && !$this->run($quote->caption, $to)) {
            return false;
        }
        $to->appendMark(CharacterRun::WRAPPER_END);

        return true;
    }

    private function child(Node $child, RunSpelling $to, int $limit): bool
    {
        $span = $this->spans[$child] ?? null;
        if ($span !== null) {
            $span->copyTo($to);

            return $to->length() <= $limit;
        }
        $from = $to->end();
        $fits = $this->spell($child, $to, $limit);
        // A block that is no quote is spelled to its end also past the limit.
        if ($fits || (!$child instanceof BlockQuote && $to->end() !== $from)) {
            $this->spans[$child] = new RunSpan($to, $from, $to->end());
        }

        return $fits;
    }
}

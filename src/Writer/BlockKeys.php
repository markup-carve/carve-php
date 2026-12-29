<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use WeakMap;

/**
 * A key for the characters of each block, null past the bounds of a `CharacterRun`. The blocks of a quote are spelled
 * together with it, so a chain of quotes within the bounds is read once and not again for each of them.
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
     * The blocks of the quotes that are within the bounds.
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
        if (isset($this->spans[$block])) {
            return $this->spans[$block]->digest();
        }
        $to = new RunSpelling();
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Writer\RunSpan> $spans */
        $spans = new WeakMap();
        if (!$this->spell($block, $to, $spans)) {
            // The blocks in it wait until their own keys are asked for, so that no buffer stays for each of many quotes.
            return '';
        }
        foreach ($spans as $inner => $span) {
            $this->spans[$inner] = $span;
        }

        return (new RunSpan($to, [0, 0, 0], $to->end()))->digest();
    }

    /**
     * Whether `$to` stays within the bounds with `$block` at its end.
     *
     * @param \MarkupCarve\Carve\Ast\Node $block
     * @param \MarkupCarve\Carve\Writer\RunSpelling $to
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Writer\RunSpan> $spans Takes the blocks of a quote.
     */
    private function spell(Node $block, RunSpelling $to, WeakMap $spans): bool
    {
        return ($block instanceof BlockQuote ? $this->quote($block, $to, $spans) : $this->run($block, $to))
            && $to->length() <= CharacterRun::MAX_LENGTH;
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
     * What `CharacterRun` gives for a quote, from the runs of its blocks.
     *
     * @param \MarkupCarve\Carve\Ast\Node\BlockQuote $quote
     * @param \MarkupCarve\Carve\Writer\RunSpelling $to
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Writer\RunSpan> $spans
     */
    private function quote(BlockQuote $quote, RunSpelling $to, WeakMap $spans): bool
    {
        $to->appendMark(CharacterRun::WRAPPER_START);
        foreach ($this->read->childList($quote) as $child) {
            $from = $to->end();
            if (!$this->spell($child, $to, $spans)) {
                return false;
            }
            $spans[$child] = new RunSpan($to, $from, $to->end());
        }
        if ($quote->caption !== null && !$this->run($quote->caption, $to)) {
            return false;
        }
        $to->appendMark(CharacterRun::WRAPPER_END);

        return true;
    }
}

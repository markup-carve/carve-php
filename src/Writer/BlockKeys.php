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
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Writer\RunSpan>
     */
    private WeakMap $spans;

    public function __construct(private readonly NodeRead $read)
    {
        $this->spans = new WeakMap();
    }

    public function of(Node $block): ?string
    {
        if (!isset($this->spans[$block])) {
            $this->spell($block, new RunSpelling());
        }

        return $this->spans[$block]->digest();
    }

    /**
     * Whether `$block` is within the bounds.
     */
    private function spell(Node $block, RunSpelling $to): bool
    {
        $from = $to->end();
        $fits = $block instanceof BlockQuote ? $this->quote($block, $to) : $this->run($block, $to);
        $this->spans[$block] = new RunSpan($to, $from, $fits ? $to->end() : null);

        return $fits;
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
     * What `CharacterRun` gives for a quote, from the runs of its blocks. Past the bounds, the blocks that are left wait
     * until their own keys are asked for.
     */
    private function quote(BlockQuote $quote, RunSpelling $to): bool
    {
        $last = $to->length() + CharacterRun::MAX_LENGTH;
        $to->appendMark(CharacterRun::WRAPPER_START);
        foreach ($this->read->childList($quote) as $child) {
            if (!$this->spell($child, $to) || $to->length() > $last) {
                return false;
            }
        }
        if ($quote->caption !== null && !$this->run($quote->caption, $to)) {
            return false;
        }
        $to->appendMark(CharacterRun::WRAPPER_END);

        return $to->length() <= $last;
    }
}

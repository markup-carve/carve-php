<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;

/**
 * C2-W-090: the signs of smart punctuation that the text before them joins to a longer run, which stays text
 * (C2-I-115). Such a run is no construct, so no parse of it reports an opener.
 *
 * @internal
 */
final class JoinedSigns
{
    /**
     * The end of a text that the run of the sign behind it takes in.
     *
     * @var string
     */
    private const HEAD = '/(?:<|<?-+|<?=+)\z/';

    /**
     * One bar more than an arrow has decides (C2-I-115).
     *
     * @var int
     */
    private const HEAD_LENGTH = 4;

    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * The last character of each text below `$nodes` that joins the sign behind it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function repairs(array $nodes): array
    {
        $repairs = [];
        foreach ($nodes as $node) {
            foreach ($node->slotLists() as $children) {
                foreach ($children as $at => $child) {
                    if ($child->kind === NodeType::Text && $this->joins($child->value ?? '', $children, $at + 1)) {
                        $repairs[] = new Escape($child, strlen($child->value ?? '') - 1);
                    }
                }
            }
        }

        return $repairs;
    }

    /**
     * @param string $text
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $at The index of the sign.
     */
    private function joins(string $text, array $nodes, int $at): bool
    {
        $source = $this->source($nodes[$at] ?? null);
        if ($source === '' || preg_match(self::HEAD, substr($text, -self::HEAD_LENGTH), $match) !== 1) {
            return false;
        }
        if ($this->isDash($source)) {
            for ($at++; $this->isDash($this->source($nodes[$at] ?? null)); $at++) {
                $source .= $this->source($nodes[$at]);
            }
        }
        // The letter keeps the run from opening a block.
        $line = Compare::parseChunk($this->w, 'a' . $match[0] . $source)->children()[0] ?? null;
        $start = $line?->children()[0] ?? null;

        return $start?->kind === NodeType::Text && strlen($start->value ?? '') > strlen($match[0]) + 1;
    }

    private function source(?Node $node): string
    {
        return $node?->kind === NodeType::SmartPunctuation ? (string)$node->string('source') : '';
    }

    private function isDash(string $source): bool
    {
        return $source === Tables::SMART_SOURCES['en_dash'] || $source === Tables::SMART_SOURCES['em_dash'];
    }
}

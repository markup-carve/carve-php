<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-088: later closers of a bracket that closed early in a failed kind rescue round.
 *
 * @internal
 */
final class BracketChains
{
    private readonly Compare $compare;

    public function __construct(private readonly Check $failed)
    {
        $this->compare = $failed->compare();
    }

    /**
     * Behind an escaped `]` that closed a bracket early, each later `]` of its text closes the same bracket once the
     * one before it is escaped: all of them up to the first unescaped `[` of that text.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function laterClosers(): array
    {
        $first = [];
        foreach ($this->failed->closers as $closer) {
            $id = spl_object_id($closer->node);
            if (($closer->node->value[$closer->at] ?? '') === ']' && $closer->at < ($first[$id]->at ?? PHP_INT_MAX)) {
                $first[$id] = $closer;
            }
        }
        $later = [];
        foreach ($first as $closer) {
            $value = $closer->node->value ?? '';
            for ($k = $closer->at + 1, $n = strlen($value); $k < $n; $k++) {
                $k += strcspn($value, '[]', $k);
                if ($k >= $n || $this->compare->isEscaped($closer->node, $k)) {
                    continue;
                }
                if ($value[$k] === '[') {
                    break;
                }
                $later[] = new Escape($closer->node, $k);
            }
        }

        return $later;
    }
}

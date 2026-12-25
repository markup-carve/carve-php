<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * A backslash before the character at byte `at` of the text `node`. carve-js keeps an escape as a `[TextNode, number]`
 * tuple and tests sets of them by identity, so each escape is an object here too.
 *
 * @internal
 */
final class Escape
{
    public function __construct(public readonly Node $node, public readonly int $at)
    {
    }

    /**
     * Whether this escape marks a backtick.
     */
    public function isTick(): bool
    {
        return ($this->node->value ?? '')[$this->at] === Atom::TICK;
    }

    /**
     * The character behind the escaped one, or an empty string at the end of the text.
     */
    public function behind(): string
    {
        return substr($this->node->value ?? '', $this->at + 1, 1);
    }
}

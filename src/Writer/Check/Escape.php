<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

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
     * Whether `$escapes` holds escapes and each is of a backtick.
     *
     * @param array<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     */
    public static function allTicks(array $escapes): bool
    {
        foreach ($escapes as $escape) {
            if (($escape->node->value ?? '')[$escape->at] !== '`') {
                return false;
            }
        }

        return $escapes !== [];
    }
}

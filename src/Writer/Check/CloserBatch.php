<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * Advances one or more identical delimiter runs reported by one read-back comparison.
 *
 * @internal
 */
final class CloserBatch
{
    /**
     * The escape of a round that asks for nothing but the escape of one construct's opener (write-chain.ts).
     */
    public static function openerOnly(Check $check): ?Escape
    {
        if (
            count($check->escapes) !== 1 || count($check->forms) + count($check->retracted) + count($check->trials) > 0
            || $check->losses !== [] || $check->misaligned || count($check->constructs) !== 1
        ) {
            return null;
        }
        $escape = $check->escapes[0];

        return Check::has($check->constructs, $escape) ? $escape : null;
    }

    /**
     * A text node can expose the same pair closer at successive offsets. Take the following identical marks in the
     * run together instead of reparsing the whole group for each closer. The same decision applies when equal text
     * nodes occur more than once in a group. Read-back and escape pruning still decide the result.
     */
    public static function extend(Check $check): void
    {
        if (
            $check->escapes === [] || count($check->escapes) !== count($check->closers) || $check->constructs !== []
            || $check->forms !== []
            || $check->retracted !== [] || $check->trials !== [] || $check->misaligned
        ) {
            return;
        }
        $openers = $check->escapes;
        $first = $openers[0];
        $value = $first->node->value ?? '';
        $pair = substr($value, $first->at, 2);
        if (strlen($pair) !== 2 || $pair[1] !== '}' || !ctype_punct($pair[0])) {
            return;
        }
        $seen = [];
        foreach ($openers as $escape) {
            $id = spl_object_id($escape->node);
            if (
                isset($seen[$id]) || !Check::has($check->closers, $escape) || $escape->at !== $first->at
                || ($escape->node->value ?? '') !== $value
            ) {
                return;
            }
            $seen[$id] = true;
        }
        for ($offset = $first->at + 2, $end = strlen($value); $offset + 1 < $end; $offset += 2) {
            if (substr($value, $offset, 2) !== $pair) {
                break;
            }
            foreach ($openers as $escape) {
                Compare::escapeAt($check, $escape->node, $offset);
            }
        }
    }
}

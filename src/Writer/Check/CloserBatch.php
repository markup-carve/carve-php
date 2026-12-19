<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

/**
 * Advances one or more identical delimiter runs reported by one read-back comparison.
 *
 * @internal
 */
final class CloserBatch
{
    public function __construct(private readonly Check $c)
    {
    }

    /**
     * The escape of a round that asks for nothing but the escape of one construct's opener (write-chain.ts).
     */
    public function openerOnly(): ?Escape
    {
        if (
            count($this->c->escapes) !== 1 || count($this->c->forms) + count($this->c->retracted) + count($this->c->trials) > 0
            || $this->c->losses !== [] || $this->c->misaligned || count($this->c->constructs) !== 1
        ) {
            return null;
        }
        $escape = $this->c->escapes[0];

        return Check::has($this->c->constructs, $escape) ? $escape : null;
    }

    /**
     * A text node can expose the same pair closer at successive offsets. Take the following identical marks in the
     * run together instead of reparsing the whole group for each closer. The same decision applies when equal text
     * nodes occur more than once in a group. Read-back and escape pruning still decide the result.
     */
    public function extend(): void
    {
        if (
            $this->c->escapes === [] || count($this->c->escapes) !== count($this->c->closers) || $this->c->constructs !== []
            || $this->c->forms !== []
            || $this->c->retracted !== [] || $this->c->trials !== [] || $this->c->misaligned
        ) {
            return;
        }
        $openers = $this->c->escapes;
        $first = $openers[0];
        $value = $first->node->value ?? '';
        $pair = substr($value, $first->at, 2);
        if (strlen($pair) !== 2 || $pair[1] !== Marks::RBRACE || !ctype_punct($pair[0])) {
            return;
        }
        $seen = [];
        foreach ($openers as $escape) {
            $id = spl_object_id($escape->node);
            if (
                isset($seen[$id]) || !Check::has($this->c->closers, $escape) || $escape->at !== $first->at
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
                $this->c->compare()->escapeAt($escape->node, $offset);
            }
        }
    }
}

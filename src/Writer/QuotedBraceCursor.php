<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-I-033. Scan a text node in byte order so the pair rules and the writer agree on literal backslashes.
 *
 * @internal
 */
final class QuotedBraceCursor
{
    private int $offset = 0;

    private bool $brace = false;

    private string $quote = '';

    public function contains(string $value, int $at): bool
    {
        while ($this->offset < $at) {
            $char = $value[$this->offset];
            if ($this->quote !== '') {
                if ($char === Atom::ESCAPE) {
                    $this->offset += 2;

                    continue;
                }
                if ($char === $this->quote) {
                    $this->quote = '';
                }
            } elseif ($char === Marks::LBRACE) {
                $this->brace = true;
            } elseif ($char === Marks::RBRACE) {
                $this->brace = false;
            } elseif ($this->brace && isset(Marks::ATTRIBUTE_QUOTES[$char])) {
                $this->quote = $char;
            }
            $this->offset++;
        }

        return $this->quote !== '';
    }
}

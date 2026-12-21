<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * @internal
 */
trait WriteLineCaretEscapes
{
    /**
     * Whether the local candidate differs from the parsed source only by escapes before caret-space text.
     */
    private function onlyLineCaretEscapes(string $source, string $written): bool
    {
        $at = 0;
        $out = 0;
        $lineStart = 0;
        $sourceLength = strlen($source);
        $writtenLength = strlen($written);
        if ($writtenLength <= $sourceLength || !str_contains($written, '\\^ ')) {
            return false;
        }
        while ($at < $sourceLength && $out < $writtenLength) {
            if ($source[$at] === $written[$out]) {
                if ($source[$at] === "\n") {
                    $lineStart = $at + 1;
                }
                $at++;
                $out++;

                continue;
            }
            if ($written[$out] !== Atom::ESCAPE || substr($source, $at, 2) !== '^ ') {
                return false;
            }
            // Only indentation and simple container markers can precede a line caret here.
            // Leave literal text and more complex prefixes to the normal repair pass.
            if ($at !== $lineStart && !$this->caretContainerPrefix(substr($source, $lineStart, $at - $lineStart))) {
                return false;
            }
            $out++;
        }

        return $at === $sourceLength && $out === $writtenLength;
    }

    private function caretContainerPrefix(string $prefix): bool
    {
        return preg_match('/\A[ \t]*+(?:>[ \t]*+|[-*+][ \t]++)*+\z/', $prefix) === 1;
    }
}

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
     * Whether the local candidate differs from the parsed source only by escapes before caret-space text at line starts.
     */
    private function onlyLineCaretEscapes(string $source, string $written): bool
    {
        $at = 0;
        $out = 0;
        $added = false;
        $sourceLength = strlen($source);
        $writtenLength = strlen($written);
        if ($writtenLength <= $sourceLength || !str_contains($written, '\\^ ')) {
            return false;
        }
        while ($at < $sourceLength && $out < $writtenLength) {
            if ($source[$at] === $written[$out]) {
                $at++;
                $out++;

                continue;
            }
            if ($written[$out] !== Atom::ESCAPE || substr($source, $at, 2) !== '^ ') {
                return false;
            }
            // A prefix may be container syntax or literal text. Leave that distinction to the full repair pass.
            if ($at > 0 && $source[$at - 1] !== "\n") {
                return false;
            }
            $added = true;
            $out++;
        }

        return $added && $at === $sourceLength && $out === $writtenLength;
    }
}

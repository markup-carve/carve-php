<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * The escapes a spelled alt text takes for the place it stands in.
 *
 * @internal
 */
final readonly class AltLines
{
    public function escaped(string $alt, bool $inCell): string
    {
        return $inCell ? $this->pipes($alt) : $this->lines($alt);
    }

    /**
     * C2-W-097: only interior lines stand alone between the image brackets.
     * A table cell joins lines and escapes its own pipes instead.
     */
    private function lines(string $alt): string
    {
        if (!str_contains($alt, "\n")) {
            return $alt;
        }
        $lines = explode("\n", $alt);
        $last = count($lines) - 1;
        for ($i = 1; $i < $last; $i++) {
            $line = $lines[$i];
            $end = strlen($line);
            if (
                LineShapes::isThematic($line, 0, $end)
                || (str_starts_with($line, Shape::PIPE) && TableBuilder::split($line, 0, $end) !== null)
            ) {
                $lines[$i] = '\\' . $line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * C2-W-098, C2-B-224: in a cell every pipe of spelled alt text takes a backslash; the cell reads `\|` as a pipe
     * before the alt source, so the spelling reads back. A pipe behind an escaped backslash is bare and takes one too.
     *
     * @param string $text
     *
     * @return string
     */
    private function pipes(string $text): string
    {
        return (string)preg_replace_callback(
            '/(\\\\*)' . Shape::PIPE_PATTERN . '/',
            static fn (array $m): string => $m[1] . (strlen($m[1]) % 2 === 0 ? Atom::ESCAPE . Shape::PIPE : Shape::PIPE),
            $text,
        );
    }
}

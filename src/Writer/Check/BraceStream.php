<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterTables;

/**
 * C2-W-125 row one: the literal braces of one missing node, from the last to the first.
 *
 * @internal
 */
final class BraceStream
{
    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts The texts the row searches, in its order.
     * @param list<string> $closers The closing mark behind each text: the row takes only braces that read as a braced
     *   opener.
     */
    public function __construct(private readonly array $texts, private readonly array $closers)
    {
    }

    /**
     * The last brace the row can still take.
     */
    public function last(Compare $compare): ?Escape
    {
        foreach ($this->texts as $index => $text) {
            $value = $text->value ?? '';
            $length = strlen($value);
            for (
                $at = strrpos($value, Marks::LBRACE);
                $at !== false;
                $at = $at > 0 ? strrpos($value, Marks::LBRACE, $at - 1 - $length) : false
            ) {
                if ($this->takes($value, $at, $this->closers[$index]) && $compare->takesEscape($text, $at)) {
                    return new Escape($text, $at);
                }
            }
        }

        return null;
    }

    private function takes(string $value, int $at, string $closer): bool
    {
        $next = $value[$at + 1] ?? $closer;

        return $next !== '' && isset(WriterTables::BRACED_NODES[$next]);
    }
}

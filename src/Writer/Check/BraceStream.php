<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterTables;

/**
 * C2-W-125 row one: the literal braces of one missing node, which the rounds of the kind rescue escape one by one from
 * the last to the first. The row that places such an escape records the stream it stands in.
 *
 * @internal
 */
final class BraceStream
{
    /**
     * The escape the row placed. Held here, so that its object id, the key of `Check::$braceStreams`, stays its own.
     */
    public ?Escape $asked = null;

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner The missing node.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts The texts the row searches, in its order.
     * @param list<string>|null $closers Where the row takes only braces that read as a braced opener, the closing mark
     *   behind each text; null where it takes every brace.
     */
    public function __construct(public readonly Node $owner, private readonly array $texts, private readonly ?array $closers)
    {
    }

    public function continues(self $earlier): bool
    {
        return $this->owner === $earlier->owner && $this->closers === $earlier->closers;
    }

    /**
     * The last brace the row can still take.
     */
    public function last(Compare $compare): ?Escape
    {
        foreach ($this->braces($compare) as $brace) {
            return $brace;
        }

        return null;
    }

    /**
     * The braces the row can still take, the last one first.
     *
     * @return iterable<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function braces(Compare $compare): iterable
    {
        $seen = [];
        foreach ($this->texts as $index => $text) {
            $value = $text->value ?? '';
            $length = strlen($value);
            for (
                $at = strrpos($value, Marks::LBRACE);
                $at !== false;
                $at = $at > 0 ? strrpos($value, Marks::LBRACE, $at - 1 - $length) : false
            ) {
                // Nested nodes can end in the same text.
                $key = spl_object_id($text) . '.' . $at;
                if (!isset($seen[$key]) && $this->takes($value, $at, $this->closers[$index] ?? null) && $compare->takesEscape($text, $at)) {
                    $seen[$key] = true;

                    yield new Escape($text, $at);
                }
            }
        }
    }

    private function takes(string $value, int $at, ?string $closer): bool
    {
        if ($closer === null) {
            return true;
        }
        $next = $value[$at + 1] ?? $closer;

        return $next !== '' && isset(WriterTables::BRACED_NODES[$next]);
    }
}

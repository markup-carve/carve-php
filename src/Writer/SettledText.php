<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * What the source of a text reads as where its value has no spelling: a line end is a break or, in a cell, a space.
 *
 * @internal
 */
final readonly class SettledText
{
    private NodeRead $read;

    public function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Text $text
     * @param bool $isFirst Whether nothing stands in front of it in its block.
     * @param bool $isLast Whether nothing stands behind it.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node|null>|null Null in the list for a blank line, null where the value has no
     *   other form.
     */
    public function lines(Text $text, bool $isFirst, bool $isLast): ?array
    {
        if (!str_contains($text->value, "\n") || $this->read->hasAny($text, LineEndBlanks::KEEPING_FIELDS)) {
            return null;
        }
        $nodes = [];
        // Each second part is what stands between two lines. A CR of its own is content (C2-B-010).
        $parts = preg_split('/((?<![ \t])(?:[ \t]*+\r?\n)++[ \t]*+)/', $text->value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $last = count($parts) - 1;
        foreach ($parts as $at => $part) {
            if ($at % 2 === 1) {
                $isAtEdge = ($isFirst && $at === 1 && $parts[0] === '') || ($isLast && $at === $last - 1 && $parts[$last] === '');
                if (!$isAtEdge) {
                    $nodes[] = substr_count($part, "\n") > 1 ? null : new SoftBreak();
                }
            } elseif ($part !== '') {
                $nodes[] = $this->read->with($text, ['value' => $part]);
            }
        }

        return $nodes;
    }

    /**
     * The text at the start of a line without the blanks that the reader drops there.
     */
    public function withoutIndent(Text $text): Text
    {
        $value = ltrim($text->value, " \t");

        return $value === $text->value || $this->read->hasAny($text, LineEndBlanks::KEEPING_FIELDS)
            ? $text : $this->read->with($text, ['value' => $value]);
    }

    /**
     * The text of a table cell, whose content is one line.
     */
    public function inCell(Text $text): ?Text
    {
        $value = str_replace(["\r\n", "\n"], ' ', $text->value);

        return $value === $text->value ? null : $this->read->with($text, ['value' => $value]);
    }
}

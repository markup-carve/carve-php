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
        $lines = explode("\n", $text->value);
        $last = count($lines) - 1;
        $ends = 0;
        foreach ($lines as $at => $line) {
            // Blanks at a line end or start are dropped. A CR in front of the LF belongs to it, any other is content (C2-B-010).
            $content = $at === 0 ? $line : ltrim($line, " \t");
            if ($at < $last) {
                $content = rtrim(str_ends_with($content, "\r") ? substr($content, 0, -1) : $content, " \t");
            }
            if ($content !== '') {
                if ($ends > 0 && ($nodes !== [] || !$isFirst)) {
                    $nodes[] = $ends > 1 ? null : new SoftBreak();
                }
                $nodes[] = $this->read->with($text, ['value' => $content]);
                $ends = 0;
            }
            $ends += $at < $last ? 1 : 0;
        }
        if ($ends > 0 && !$isLast && ($nodes !== [] || !$isFirst)) {
            $nodes[] = $ends > 1 ? null : new SoftBreak();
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
     * The text of a table cell, whose content is one line. A CR stays, as in {@see CellLineFeeds}.
     */
    public function inCell(Text $text): ?Text
    {
        $value = str_replace("\n", ' ', $text->value);

        return $value === $text->value ? null : $this->read->with($text, ['value' => $value]);
    }
}

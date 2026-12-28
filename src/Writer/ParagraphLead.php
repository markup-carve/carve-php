<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The lines in front of the text of a paragraph. A blank line there cuts the attribute line above the paragraph off, and a
 * line comment reads back as a block between the two.
 *
 * @internal
 */
final class ParagraphLead
{
    /**
     * @var string
     */
    private const BLANKS = " \t\r\n";

    /**
     * Whether the last line so far is a comment, which takes the rest of its line.
     */
    private bool $inComment = false;

    private bool $hasText = false;

    private bool $isCutOff = false;

    /**
     * @param bool $leavesOutBlanks Whether the writer leaves out the blank lines at the start, as it does behind a marker. It
     *   keeps one with a carriage return.
     */
    public function __construct(private bool $leavesOutBlanks)
    {
    }

    public function inComment(): bool
    {
        return $this->inComment;
    }

    public function hasText(): bool
    {
        return $this->hasText;
    }

    /**
     * Whether the text, if any, does not stand on the line below the attribute line or below the comments there.
     */
    public function isCutOff(): bool
    {
        return $this->isCutOff || !$this->hasText;
    }

    /**
     * A line comment; false where it stands in another one.
     */
    public function startsComment(): bool
    {
        if ($this->inComment) {
            return false;
        }
        $this->leavesOutBlanks = false;

        return $this->inComment = true;
    }

    public function add(string $written): void
    {
        if ($this->inComment) {
            $end = strpos($written, "\n");
            if ($end === false) {
                return;
            }
            $this->inComment = false;
            $written = substr($written, $end + 1);
        }
        $count = strspn($written, self::BLANKS);
        $blank = substr($written, 0, $count);
        $this->leavesOutBlanks = $this->leavesOutBlanks && !str_contains($blank, "\r");
        $this->isCutOff = $this->isCutOff || (!$this->leavesOutBlanks && str_contains($blank, "\n"));
        $this->hasText = $count < strlen($written);
    }
}

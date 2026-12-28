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
     * Whether the last line so far is a comment, which takes the rest of its line.
     */
    private bool $inComment = false;

    private bool $hasText = false;

    /**
     * Whether the line so far ends in a carriage return, which is text unless a line feed follows.
     */
    private bool $endsInReturn = false;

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
     * A line comment; false where it stands in another one or behind text.
     */
    public function startsComment(): bool
    {
        $this->hasText = $this->hasText || $this->endsInReturn;
        if ($this->inComment || $this->hasText) {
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
        $written = ($this->endsInReturn ? "\r" : '') . $written;
        $lines = preg_match('/^(?:[ \t]*+\r?+\n)*+/', $written, $match) === 1 ? $match[0] : '';
        $this->leavesOutBlanks = $this->leavesOutBlanks && !str_contains($lines, "\r");
        $this->isCutOff = $this->isCutOff || (!$this->leavesOutBlanks && $lines !== '');
        $rest = ltrim(substr($written, strlen($lines)), " \t");
        $this->endsInReturn = $rest === "\r";
        $this->hasText = $rest !== '' && !$this->endsInReturn;
    }
}

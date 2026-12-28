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
     * Stands for a line comment in written text.
     *
     * @var string
     */
    public const COMMENT = "\0";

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

    /**
     * The writer keeps the blank lines behind a node that it writes as nothing.
     */
    public function keepBlanks(): void
    {
        $this->leavesOutBlanks = false;
    }

    /**
     * @param string $written With `COMMENT` for each line comment.
     */
    public function add(string $written): void
    {
        $written = ($this->endsInReturn ? "\r" : '') . $written;
        $length = strlen($written);
        $at = 0;
        while ($at < $length) {
            if ($this->inComment) {
                $end = strpos($written, "\n", $at);
                if ($end === false) {
                    return;
                }
                $this->inComment = false;
                $at = $end + 1;
            }
            $lines = $this->blankLines($written, $at);
            $this->leavesOutBlanks = $this->leavesOutBlanks && !str_contains($lines, "\r");
            $this->isCutOff = $this->isCutOff || (!$this->leavesOutBlanks && $lines !== '');
            $at += strlen($lines);
            $at += strspn($written, " \t", $at);
            // The writer drops the blanks at the end of a line.
            $this->endsInReturn = rtrim(substr($written, $at, $at < $length && $written[$at] === "\r" ? null : 0), " \t") === "\r";
            $this->hasText = $at < $length && !$this->endsInReturn;
            if (!$this->hasText || $written[$at] !== self::COMMENT) {
                return;
            }
            $this->hasText = false;
            $this->inComment = true;
            $this->leavesOutBlanks = false;
        }
    }

    /**
     * The blank lines at `$at`. A carriage return is no blank where no line feed follows it.
     */
    private function blankLines(string $written, int $at): string
    {
        $blanks = substr($written, $at, strspn($written, " \t\r\n", $at));
        if (preg_match('/\r(?!\n)/', $blanks, $match, PREG_OFFSET_CAPTURE) === 1) {
            $blanks = substr($blanks, 0, $match[0][1]);
        }

        return substr($blanks, 0, (int)strrpos("\n" . $blanks, "\n"));
    }
}

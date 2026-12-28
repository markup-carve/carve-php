<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\WriterBlocks as Shape;

/**
 * What a line comment of the read-back took of the source behind it (C2-I-023), read once from front to back. The
 * texts are compared without backslashes, as the comment holds the escapes of a text it took.
 *
 * @internal
 */
final class OpenComment
{
    /**
     * @var string
     */
    private const BLANK = " \t";

    /**
     * Whether the next supplied node starts at the cursor. Otherwise its text is searched for.
     */
    public bool $exact = true;

    private int $at = 0;

    /**
     * @param string $text What the comment took.
     * @param string $path The path of the supplied comment.
     * @param bool $starts Whether `$text` is the whole comment, which has no blanks at its start.
     */
    public function __construct(private readonly string $text, public readonly string $path, private bool $starts)
    {
    }

    public function atEnd(): bool
    {
        return $this->at === strlen($this->text);
    }

    /**
     * Moves behind a text of the source. False where the comment does not hold it.
     */
    public function take(string $line): bool
    {
        $text = str_replace('\\', '', $line);
        $text = $this->starts ? ltrim($text, self::BLANK) : $text;
        $from = $this->exact ? $this->at : strpos($this->text, $text, $this->at);
        if ($from === false || !$this->holds($text, $from)) {
            // The end of the line has no blanks.
            $text = rtrim($text, self::BLANK . "\r");
            $from = strlen($this->text) - strlen($text);
            if ($from < $this->at || ($this->exact && $from > $this->at) || !$this->holds($text, $from)) {
                return false;
            }
        }
        $this->at = $from + strlen($text);
        $this->starts = $this->starts && $text === '';
        $this->exact = $this->exact || trim($text) !== '';

        return true;
    }

    /**
     * Moves behind parts of the spelling of a node, in order. False where the comment does not hold them.
     *
     * @param list<string> $parts
     */
    public function takeNode(array $parts): bool
    {
        $at = $this->at;
        foreach ($parts as $part) {
            $part = str_replace('\\', '', $part);
            $from = strpos($this->text, $part, $at);
            if ($from === false) {
                return false;
            }
            $at = $from + strlen($part);
        }
        $this->at = $at;

        return true;
    }

    /**
     * Moves behind a text of only blanks. The value of a comment has none at its start.
     */
    public function takeBlanks(string $blanks): bool
    {
        return $this->starts || $this->takeNode([$blanks]);
    }

    /**
     * Moves behind another line comment.
     */
    public function takeComment(string $value): bool
    {
        $from = $this->at + ($this->exact ? strspn($this->text, self::BLANK, $this->at) : 0);
        $last = $this->exact ? $from : strlen($this->text);
        while (($marker = strpos($this->text, Shape::LINE_COMMENT, $from)) !== false && $marker <= $last) {
            $start = $marker + strlen(Shape::LINE_COMMENT);
            $start += strspn($this->text, self::BLANK, $start);
            if ($this->holds($value, $start)) {
                $this->at = $start + strlen($value);
                $this->exact = true;
                $this->starts = $value === '';

                return true;
            }
            $from = $marker + 1;
        }

        return false;
    }

    private function holds(string $text, int $at): bool
    {
        return substr_compare($this->text, $text, $at, strlen($text)) === 0;
    }
}

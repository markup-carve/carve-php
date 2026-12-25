<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * An authored abbreviation definition line behind its quote and list markers.
 *
 * @internal
 */
final class GfmDefinitionLine
{
    /**
     * @var string
     */
    private const LINE = '/\A((?: {0,3}(?:> ?|(?:[-+*]|[0-9]{1,9}[.)]) ))*+)( {0,3})(\*\[[^\]\r\n]+\]:[ \t]+.*)\z/s';

    /**
     * A line that starts a block interrupting the definition's paragraph.
     *
     * @var string
     */
    private const INTERRUPT = '/\A {0,3}(?:#{1,6}(?:[ \t]|\z)|>|[-+*][ \t]+\S|1[.)][ \t]+\S|`{3,}|~{3,}'
        . '|(?:\*[ \t]*){3,}\z|(?:-[ \t]*){3,}\z|(?:_[ \t]*){3,}\z)/';

    /**
     * Whether the definition stands on the marker line of a list item.
     */
    public readonly bool $opensItem;

    /**
     * The quote markers of the next lines, with spaces for the list markers before them.
     */
    private readonly string $quote;

    /**
     * The spaces after them that belong to the containers.
     */
    private readonly int $indent;

    /**
     * @param string $prefix
     * @param string $content The definition itself.
     */
    private function __construct(public readonly string $prefix, public readonly string $content)
    {
        $next = (string)preg_replace('/[^> ]/', ' ', $prefix);
        $this->opensItem = $next !== $prefix;
        $quote = strrpos($next, '>');
        $length = $quote === false ? 0 : $quote + 1 + strspn($next, ' ', $quote + 1, 1);
        $this->quote = substr($next, 0, $length);
        $this->indent = strlen($next) - $length;
    }

    public static function read(string $line): ?self
    {
        return preg_match(self::LINE, $line, $match) === 1 ? new self($match[1] . $match[2], $match[3]) : null;
    }

    /**
     * What a paragraph line in the same containers starts with.
     */
    public function next(): string
    {
        return $this->quote . str_repeat(' ', $this->indent);
    }

    /**
     * The text of a line that continues the definition's paragraph, or null when it does not.
     */
    public function continued(string $line): ?string
    {
        if ($this->quote !== '' && !str_starts_with($line, $this->quote)) {
            return null;
        }
        $line = substr($line, strlen($this->quote));
        $line = substr($line, min(strspn($line, ' '), $this->indent));

        return trim($line, " \t") === '' || preg_match(self::INTERRUPT, $line) === 1 ? null : ltrim($line, " \t");
    }
}

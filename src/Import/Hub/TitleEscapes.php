<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;

/**
 * league/commonmark unescapes (and decodes) a line of a link reference title before it looks for the closing
 * delimiter, so an escaped delimiter at the end of the line closes a title that continues on the next. Such an escape
 * is parsed as a mark of the same byte length, so source offsets hold, and restored in the titles once parsed.
 */
final class TitleEscapes
{
    /**
     * An escaped `'`, `"` or `)` that ends a line, after an even run of backslashes.
     *
     * @var string
     */
    private const LINE_END_ESCAPE = '/(?<!\\\\)(?:\\\\\\\\)*\\K\\\\([\'")])(?=\r\n|\r|\n)/';

    /**
     * The C1 controls PU1, PU2 and STS, two bytes each like the escape.
     *
     * @var array<string, string>
     */
    private const MARKS = ["'" => "\u{91}", '"' => "\u{92}", ')' => "\u{93}"];

    /**
     * @param string $input
     * @param \Closure(string): \League\CommonMark\Node\Block\Document $parse Parses a probe like the import does.
     *
     * @return string|null The input to parse with `restore()` registered, or null when no title holds such an escape.
     */
    public static function protect(string $input, Closure $parse): ?string
    {
        if (
            !str_contains($input, ']:') || preg_match('/[\x{91}-\x{93}]/u', $input) !== 0
            || preg_match_all(self::LINE_END_ESCAPE, $input, $escapes, PREG_OFFSET_CAPTURE) === 0
        ) {
            return null;
        }
        // Each escape gets a numbered mark in the probe, so the titles league reads tell which ones they hold.
        $mark = self::MARKS["'"];
        $probe = $input;
        foreach (array_reverse($escapes[0], true) as $index => [$escape, $offset]) {
            $probe = substr_replace($probe, $mark . $index . $mark, $offset, strlen($escape));
        }
        $inTitle = [];
        foreach ($parse($probe)->getReferenceMap() as $reference) {
            preg_match_all('/' . $mark . '(\d+)' . $mark . '/u', $reference->getTitle(), $marks);
            foreach ($marks[1] as $index) {
                $inTitle[(int)$index] = true;
            }
        }
        if ($inTitle === []) {
            return null;
        }
        foreach ($escapes[1] as $index => [$delimiter, $offset]) {
            if (isset($inTitle[$index])) {
                $input = substr_replace($input, self::MARKS[$delimiter], $offset - 1, 2);
            }
        }

        return $input;
    }

    public static function restore(DocumentParsedEvent $event): void
    {
        $delimiters = array_flip(self::MARKS);
        foreach ($event->getDocument()->iterator() as $node) {
            if (($node instanceof Link || $node instanceof Image) && preg_match('/[\x{91}-\x{93}]/u', (string)$node->getTitle()) === 1) {
                $node->setTitle(strtr((string)$node->getTitle(), $delimiters));
            }
        }
    }
}

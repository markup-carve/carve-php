<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\AbstractStringContainer;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\StringContainerInterface;

/**
 * league/commonmark unescapes (and decodes) a line of a link reference title before it looks for the closing
 * delimiter, so an escaped delimiter at the end of the line closes the title there. Such an escape is parsed as a mark
 * of the same byte length, so source offsets hold, and restored once the document is parsed.
 *
 * @internal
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
     * @param \Closure(string): array{\League\CommonMark\Node\Block\Document, \Closure(): string} $parse Parses a
     *   probe like the import does: the document, and a call that renders everything it shows, raw content included.
     *
     * @return string|null The input to parse with `restore()` registered, or null when league closes no title early.
     */
    public static function protect(string $input, Closure $parse): ?string
    {
        if (
            !str_contains($input, ']:') || preg_match('/[\x{91}-\x{93}]/u', $input) !== 0
            || preg_match_all(self::LINE_END_ESCAPE, $input, $escapes, PREG_OFFSET_CAPTURE) === 0
        ) {
            return null;
        }
        $escapes = $escapes[1];
        // The first probe reads every escape as content, as CommonMark does, so a mark in a title or gone with a dropped
        // duplicate is one league would close the title at.
        [$closes, $paragraphs] = self::closes($input, $escapes, $parse, false);
        $protected = self::mark($input, $escapes, $closes);
        // A title that never closes is paragraph text; the second probe reads the escapes in paragraphs as league does.
        // Where league closes a title at one, every escape of that paragraph is text.
        $rest = array_intersect_key($escapes, array_flip(array_merge(...$paragraphs)));
        if ($rest !== []) {
            [$closes] = self::closes($protected ?? $input, $rest, $parse, true);
            $closing = array_flip($closes);
            $text = array_filter($paragraphs, fn (array $paragraph): bool => array_intersect_key(array_flip($paragraph), $closing) !== []);
            $protected = self::mark($protected ?? $input, $rest, array_merge(...array_values($text))) ?? $protected;
        }

        return $protected;
    }

    /**
     * @param string $input
     * @param array<int, array{string, int}> $escapes Each escaped delimiter and its offset.
     * @param array<int> $closes
     */
    private static function mark(string $input, array $escapes, array $closes): ?string
    {
        if ($closes === []) {
            return null;
        }
        $edits = [];
        foreach ($closes as $index) {
            [$delimiter, $offset] = $escapes[$index];
            $edits[$offset - 1] = [2, self::MARKS[$delimiter]];
        }

        return self::splice($input, $edits);
    }

    /**
     * @param string $input
     * @param array<int, array{string, int}> $escapes Each escaped delimiter and its offset.
     * @param \Closure(string): array{\League\CommonMark\Node\Block\Document, \Closure(): string} $parse
     * @param bool $asLeague Keep the escape behind its mark, so the probe reads it as league does.
     *
     * @return array{array<int>, array<array<int>>} The escapes that close a title, and those of each paragraph.
     */
    private static function closes(string $input, array $escapes, Closure $parse, bool $asLeague): array
    {
        $mark = self::MARKS["'"];
        $edits = [];
        foreach ($escapes as $index => [, $offset]) {
            $edits[$offset - 1] = [$asLeague ? 0 : 2, $mark . $index . $mark];
        }
        [$document, $render] = $parse(self::splice($input, $edits));
        [$titles, $shown, $paragraphs] = self::strings($document);
        $inTitles = self::marks($titles);
        $inShown = self::marks($shown);
        $closes = [];
        $unseen = [];
        foreach (array_keys($escapes) as $index) {
            if (isset($inTitles[$index])) {
                $closes[] = $index;
            } elseif (!isset($inShown[$index])) {
                $unseen[] = $index;
            }
        }
        // Rendering finds the marks in other nodes; what it does not show either went with a dropped definition.
        if ($unseen !== []) {
            $rendered = self::marks($render());
            foreach ($unseen as $index) {
                if (!isset($rendered[$index])) {
                    $closes[] = $index;
                }
            }
        }
        $groups = [];
        foreach ($paragraphs as $paragraph) {
            $marks = self::marks($paragraph);
            if ($marks !== []) {
                $groups[] = array_keys($marks);
            }
        }

        return [$closes, $groups];
    }

    /**
     * @return array<int, true> The numbered probe marks in the text, in order.
     */
    private static function marks(string $text): array
    {
        $mark = self::MARKS["'"];
        preg_match_all('/' . $mark . '(\d+)' . $mark . '/u', $text, $marks);

        return array_fill_keys(array_map('intval', $marks[1]), true);
    }

    /**
     * @param string $input
     * @param array<int, array{int, string}> $edits The bytes to replace and their replacement, by offset.
     */
    private static function splice(string $input, array $edits): string
    {
        ksort($edits);
        $output = '';
        $from = 0;
        foreach ($edits as $offset => [$length, $replacement]) {
            $output .= substr($input, $from, $offset - $from) . $replacement;
            $from = $offset + $length;
        }

        return $output . substr($input, $from);
    }

    /**
     * @return array{string, string, array<string>} Reference titles, the other strings of the document, and the text
     *   of each paragraph.
     */
    private static function strings(Document $document): array
    {
        $titles = $shown = '';
        $paragraphs = [];
        foreach ($document->getReferenceMap() as $reference) {
            $titles .= $reference->getTitle() . "\n";
            $shown .= $reference->getLabel() . "\n" . rawurldecode($reference->getDestination()) . "\n";
        }
        foreach ($document->iterator() as $node) {
            if ($node instanceof StringContainerInterface) {
                $shown .= $node->getLiteral() . "\n";
            } elseif ($node instanceof Link || $node instanceof Image) {
                $shown .= $node->getTitle() . "\n" . rawurldecode($node->getUrl()) . "\n";
            } elseif ($node instanceof Paragraph) {
                $text = '';
                foreach ($node->iterator() as $inline) {
                    $text .= $inline instanceof StringContainerInterface ? $inline->getLiteral() : '';
                }
                $paragraphs[] = $text;
            }
        }

        return [$titles, $shown, $paragraphs];
    }

    /**
     * A title gets the character back; a title that never closed is paragraph text again, where the escape stood.
     *
     * @param \League\CommonMark\Event\DocumentParsedEvent $event
     * @param \Closure(string): array{\League\CommonMark\Node\Block\Document, \Closure(): string} $parse Parses like
     *   the import does.
     */
    public static function restore(DocumentParsedEvent $event, Closure $parse): void
    {
        $characters = array_flip(self::MARKS);
        $escapes = array_map(fn (string $character): string => '\\' . $character, $characters);
        $autolinks = [];
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof Link || $node instanceof Image) {
                $title = (string)$node->getTitle();
                if (preg_match('/[\x{91}-\x{93}]/u', $title) === 1) {
                    $node->setTitle(strtr($title, $characters));
                }
                // Only a GFM autolink ends a destination at a line end.
                if ($node instanceof Link && preg_match('/[\x{91}-\x{93}]/u', $node->getUrl()) === 1) {
                    $autolinks[] = [$node, strtr(self::text($node), $escapes)];
                }
            } elseif ($node instanceof AbstractStringContainer && preg_match('/[\x{91}-\x{93}]/u', $node->getLiteral()) === 1) {
                $node->setLiteral(strtr($node->getLiteral(), $node instanceof Text ? $characters : $escapes));
            }
        }
        // League reads the escape inside the autolink, and where the link ends, from the line as written.
        foreach ($autolinks as [$link, $source]) {
            $paragraph = $parse($source)[0]->firstChild();
            if (!$paragraph instanceof Paragraph) {
                continue;
            }
            foreach (iterator_to_array($paragraph->children(), false) as $child) {
                $link->insertBefore($child);
            }
            $link->detach();
        }
    }

    private static function text(Link $link): string
    {
        $text = '';
        foreach ($link->children() as $child) {
            $text .= $child instanceof Text ? $child->getLiteral() : '';
        }

        return $text;
    }
}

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
            $text = array_filter($paragraphs, fn (array $paragraph): bool => array_intersect($paragraph, $closes) !== []);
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
        foreach ($closes as $index) {
            [$delimiter, $offset] = $escapes[$index];
            $input = substr_replace($input, self::MARKS[$delimiter], $offset - 1, 2);
        }

        return $input;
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
        $probe = $input;
        foreach (array_reverse($escapes, true) as $index => [, $offset]) {
            $probe = substr_replace($probe, $mark . $index . $mark, $offset - 1, $asLeague ? 0 : 2);
        }
        [$document, $render] = $parse($probe);
        [$titles, $shown, $paragraphs] = self::strings($document);
        $closes = [];
        $unseen = [];
        foreach (array_keys($escapes) as $index) {
            $found = $mark . $index . $mark;
            if (str_contains($titles, $found)) {
                $closes[] = $index;
            } elseif (!str_contains($shown, $found)) {
                $unseen[] = $index;
            }
        }
        // Rendering finds the marks in other nodes; what it does not show either went with a dropped definition.
        if ($unseen !== []) {
            $rendered = $render();
            foreach ($unseen as $index) {
                if (!str_contains($rendered, $mark . $index . $mark)) {
                    $closes[] = $index;
                }
            }
        }
        $groups = [];
        foreach ($paragraphs as $paragraph) {
            if (preg_match_all('/' . $mark . '(\d+)' . $mark . '/u', $paragraph, $marks) > 0) {
                $groups[] = array_map('intval', $marks[1]);
            }
        }

        return [$closes, $groups];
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
            $shown .= $reference->getLabel() . "\n";
        }
        foreach ($document->iterator() as $node) {
            if ($node instanceof StringContainerInterface) {
                $shown .= $node->getLiteral() . "\n";
            } elseif ($node instanceof Link || $node instanceof Image) {
                $shown .= $node->getTitle() . "\n";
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
     */
    public static function restore(DocumentParsedEvent $event): void
    {
        $characters = array_flip(self::MARKS);
        $escapes = array_map(fn (string $character): string => '\\' . $character, $characters);
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof Link || $node instanceof Image) {
                $title = (string)$node->getTitle();
                if (preg_match('/[\x{91}-\x{93}]/u', $title) === 1) {
                    $node->setTitle(strtr($title, $characters));
                }
                if (preg_match('/[\x{91}-\x{93}]/u', $node->getUrl()) === 1) {
                    self::restoreAutolink($node, $escapes);
                }
            } elseif ($node instanceof AbstractStringContainer && preg_match('/[\x{91}-\x{93}]/u', $node->getLiteral()) === 1) {
                $node->setLiteral(strtr($node->getLiteral(), $node instanceof Text ? $characters : $escapes));
            }
        }
    }

    /**
     * Only a GFM autolink ends a destination at a line end. League reads its escape as two characters, encodes the
     * backslash, and leaves an unbalanced closing parenthesis behind the link.
     *
     * @param \League\CommonMark\Extension\CommonMark\Node\Inline\Link|\League\CommonMark\Extension\CommonMark\Node\Inline\Image $node
     * @param array<string, string> $escapes
     */
    private static function restoreAutolink(Link|Image $node, array $escapes): void
    {
        $url = strtr($node->getUrl(), $escapes);
        $text = $node->firstChild();
        $trailing = str_ends_with($url, '\\)') && substr_count($url, ')') > substr_count($url, '(');
        if ($trailing) {
            $url = substr($url, 0, -1);
            $node->insertAfter(new Text(')'));
        }
        $node->setUrl(strtr($url, ['\\' => '%5C', '"' => '%22']));
        if ($text instanceof Text) {
            $literal = strtr($text->getLiteral(), $escapes);
            $text->setLiteral($trailing && str_ends_with($literal, ')') ? substr($literal, 0, -1) : $literal);
        }
    }
}

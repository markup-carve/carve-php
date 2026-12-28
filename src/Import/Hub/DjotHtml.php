<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\DjotConverter;
use Djot\Node\Inline\Link;

/**
 * Djot to HTML with `php-collective/djot`; raw content of every format is carried as in Markdown.
 *
 * @internal
 */
final class DjotHtml
{
    public static function html(string $input, Sink $sink): string
    {
        $sink->djotAltCarrier = self::carrier($input, 'data-carve-djot-alt');
        $sink->djotNoteCarrier = self::carrier($input, 'data-carve-djot-note');
        $envelope = DjotFrontmatter::split($input);
        if ($envelope !== null) {
            $sink->frontmatterFormat = 'yaml';
            $sink->frontmatter = $envelope['value'];
            $input = $envelope['body'];
        }
        // djot.js keeps a NUL apart from an authored U+FFFD, while the library replaces the one by the other.
        $sentinel = str_contains($input, "\0") && str_contains($input, "\u{FFFD}") ? self::sentinel($input) : null;
        if ($sentinel !== null) {
            $input = str_replace("\u{FFFD}", $sentinel, $input);
        }
        $sourceInput = $input;
        [$input, $abbreviationMarker] = self::protectAbbreviationText($input);
        $sink->djotSpaceMarker = DjotCommentSpaces::marker($input);
        $parser = (new DjotBlockParser())->markCommentSpaces($sink->djotSpaceMarker)->markReplacementCharacters($sentinel);
        $sink->djotNestedLinks = new DjotNestedLinks(
            $input,
            static fn (Link $node): bool => $parser->unresolvedReference($node) !== null,
            $parser->referenceKey(...),
            // The authored keys are read when the heading references are added, which the heading labels show.
            static fn (string $key): bool => $parser->headingLabels !== [] && $parser->getReference($key) !== null
                && !isset($parser->authoredReferenceKeys[$key]),
        );
        $renderer = new DjotHtmlRenderer();
        $renderer->readReferencesOf($parser)->writeRawTo($sink)->nestLinksWith($sink->djotNestedLinks)->setSections(false);
        $converter = new DjotConverter(parser: $parser, renderer: $renderer);

        // Checked here so a document that cannot need the class does not compile it.
        $document = $converter->parse(str_contains($input, '{%') ? RejectedDjotComments::protect($input) : $input);
        $sink->djotAuthoredReferenceKeys = $parser->authoredReferenceKeys;
        if (DjotWhitespaceLoss::mayLose($input)) {
            array_push($sink->losses, ...DjotWhitespaceLoss::losses($document, $parser));
        }
        $renderer->shadowWith(new DjotShadowedReferences($parser->headingLabels, $sentinel));
        $html = $converter->render($document);
        $sink->djotNotePositions = $renderer->importedNotePositions($parser->notePositions);
        $noteLosses = str_contains($sourceInput, '{') && str_contains($sourceInput, '[^')
            ? DjotNoteAttributes::losses($sourceInput, $parser->noteDefinitions, $parser->noteAttributesKept)
            : [];
        array_push($sink->losses, ...$noteLosses);
        array_push($sink->losses, ...DjotBlockAttributes::losses($sourceInput, $parser->droppedAttributeGroups(), $noteLosses));

        if ($abbreviationMarker !== null) {
            $html = self::restore($html, $sink, $abbreviationMarker, '');
        }

        return $sentinel === null ? $html : self::restore($html, $sink, $sentinel, "\u{FFFD}");
    }

    /**
     * The library's private container boundary check also claims abbreviation-looking lines. A one-byte marker
     * keeps source offsets stable and lets ordinary block parsing retain those lines, including lazy continuations.
     *
     * @return array{string, ?string}
     */
    private static function protectAbbreviationText(string $input): array
    {
        if (!str_contains($input, '*[')) {
            return [$input, null];
        }
        $marker = self::abbreviationMarker($input);
        if ($marker === null) {
            return [$input, null];
        }
        $pattern = '/^([ \t]*+(?:(?:>[ \t]*+)|(?:[-*+]|[0-9]++[.)])(?:\{[^{}\r\n]++\})?+[ \t]++)*+)\*\[[^\]\r\n]++\]:(?=[ \t]|\r?$)/m';
        $protected = preg_replace_callback(
            $pattern,
            static fn (array $match): string => $match[1] . '*' . $marker . substr($match[0], strlen($match[1]) + 1),
            $input,
        );

        return [$protected ?? $input, $protected === $input ? null : $marker];
    }

    private static function abbreviationMarker(string $input): ?string
    {
        for ($byte = 31; $byte >= 14; $byte--) {
            if (!str_contains($input, chr($byte))) {
                return chr($byte);
            }
        }
        if (!str_contains($input, "\x7F")) {
            return "\x7F";
        }

        return null;
    }

    /**
     * A private-use character the input does not hold, from the top of the range: the library and the importers
     * mark with the lowest ones. It is as long as U+FFFD in UTF-8, so offsets stay. An input holding all of them
     * keeps the library's reading.
     */
    private static function sentinel(string $input): ?string
    {
        for ($code = 0xF8FF; $code >= 0xF000; $code--) {
            $candidate = mb_chr($code, 'UTF-8');
            if (!str_contains($input, $candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function restore(string $html, Sink $sink, string $sentinel, string $replacement): string
    {
        $sink->raw->replaceInValues($sentinel, $replacement);
        foreach ($sink->djotNotePositions as $index => $position) {
            $sink->djotNotePositions[$index]['key'] = str_replace($sentinel, $replacement, $position['key']);
        }
        $authored = [];
        foreach ($sink->djotAuthoredReferenceKeys as $key => $_) {
            $authored[str_replace($sentinel, $replacement, $key)] = true;
        }
        $sink->djotAuthoredReferenceKeys = $authored;

        return str_replace($sentinel, $replacement, $html);
    }

    private static function carrier(string $input, string $base): string
    {
        if (!str_contains(strtolower($input), $base)) {
            return $base;
        }
        preg_match_all('/' . preg_quote($base, '/') . '(?:-[0-9]+)?/iu', $input, $matches);
        $used = array_fill_keys(array_map('strtolower', $matches[0]), true);
        for ($index = 0;; $index++) {
            $candidate = $base . '-' . $index;
            if (!isset($used[$candidate])) {
                return $candidate;
            }
        }
    }
}

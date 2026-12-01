<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\DjotConverter;
use Djot\Node\Inline\Link;

/**
 * Djot to HTML with `php-collective/djot`; raw content of every format is carried as in Markdown.
 */
final class DjotHtml
{
    public static function html(string $input, Sink $sink): string
    {
        $sink->djotAltCarrier = self::imageAltCarrier($input);
        $envelope = DjotFrontmatter::split($input);
        if ($envelope !== null) {
            $sink->frontmatterFormat = 'yaml';
            $sink->frontmatter = $envelope['value'];
            $input = $envelope['body'];
        }
        $sink->djotSpaceMarker = DjotCommentSpaces::marker($input);
        $parser = (new DjotBlockParser())->markCommentSpaces($sink->djotSpaceMarker);
        $sink->djotNestedLinks = new DjotNestedLinks(
            $input,
            static fn (Link $node): bool => $parser->unresolvedReference($node) !== null,
            $parser->referenceKey(...),
        );
        $renderer = (new DjotHtmlRenderer())->readReferencesOf($parser)->writeRawTo($sink)
            ->nestLinksWith($sink->djotNestedLinks)->setSections(false);
        $converter = new DjotConverter(parser: $parser, renderer: $renderer);

        // Checked here so a document that cannot need the class does not compile it.
        $document = $converter->parse(str_contains($input, '{%') ? RejectedDjotComments::protect($input) : $input);
        if (DjotWhitespaceLoss::mayLose($input)) {
            array_push($sink->losses, ...DjotWhitespaceLoss::losses($document));
        }
        $html = $converter->render($document);
        $sink->djotNotePositions = $parser->notePositions;
        if (str_contains($input, '{') && str_contains($input, '[^')) {
            $losses = DjotNoteAttributes::losses($input, $parser->noteDefinitions, $parser->noteAttributesKept);
            array_push($sink->losses, ...$losses);
        }

        return $html;
    }

    private static function imageAltCarrier(string $input): string
    {
        $base = 'data-carve-djot-alt';
        if (!str_contains(strtolower($input), $base)) {
            return $base;
        }
        preg_match_all('/data-carve-djot-alt(?:-[0-9]+)?/iu', $input, $matches);
        $used = array_fill_keys(array_map('strtolower', $matches[0]), true);
        for ($index = 0;; $index++) {
            $candidate = $base . '-' . $index;
            if (!isset($used[$candidate])) {
                return $candidate;
            }
        }
    }
}

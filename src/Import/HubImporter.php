<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Error;
use Exception;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\Hub\AlertQuotes;
use MarkupCarve\Carve\Import\Hub\DjotCommentSpaces;
use MarkupCarve\Carve\Import\Hub\DjotHtml;
use MarkupCarve\Carve\Import\Hub\GfmAbbreviationResolution;
use MarkupCarve\Carve\Import\Hub\GfmAbbreviations;
use MarkupCarve\Carve\Import\Hub\GfmAdmonitionCarriers;
use MarkupCarve\Carve\Import\Hub\GfmAssessmentFinish;
use MarkupCarve\Carve\Import\Hub\GfmComments;
use MarkupCarve\Carve\Import\Hub\GfmDefinitionCarriers;
use MarkupCarve\Carve\Import\Hub\GfmReferences;
use MarkupCarve\Carve\Import\Hub\MarkdownDialect;
use MarkupCarve\Carve\Import\Hub\MarkdownHtml;
use MarkupCarve\Carve\Import\Hub\NoteKeys;
use MarkupCarve\Carve\Import\Hub\NoteParagraphs;
use MarkupCarve\Carve\Import\Hub\RawPlaceholders;
use MarkupCarve\Carve\Import\Hub\Sink;
use MarkupCarve\Carve\OptionErrorReason;

/**
 * Markdown, GFM and Djot import through the HTML hub (ruling of 17 November): a library renders HTML and the HTML
 * importer reads it. The hub only adds what the library HTML cannot carry on its own.
 *
 * @internal
 */
final class HubImporter
{
    /**
     * The optional Composer package and class each format renders HTML with.
     *
     * @var array{0: string, 1: string}
     */
    private const COMMONMARK = ['league/commonmark', 'League\\CommonMark\\Environment\\Environment'];

    /**
     * @var array{0: string, 1: string}
     */
    private const DJOT = ['php-collective/djot', 'Djot\\DjotConverter'];

    /**
     * @var array<string, string>
     */
    private const ALERT_KINDS = ['NOTE' => 'note', 'TIP' => 'tip', 'IMPORTANT' => 'info', 'WARNING' => 'warning', 'CAUTION' => 'danger'];

    /**
     * @var array<string>
     */
    private const EMPTY_BODIES = ['list_item', 'definition_description'];

    /**
     * A Djot note reference with no definition, or with an empty one, gets an empty note.
     *
     * @var array<string>
     */
    private const DJOT_EMPTY_BODIES = ['list_item', 'definition_description', 'footnote'];

    /**
     * @param string $input
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format Markdown, GFM or Djot.
     * @param array<string, mixed> $options `strictLosses` (C2-M-082), `allowLosses` and `maxLosses` (C2-H-204, C2-H-205).
     * @param bool $checksTree Internal: as `HtmlImporter::import()`.
     * @param bool $math Enable dollar math for Markdown/GFM.
     * @param bool $highlight Enable the optional GFM highlight dialect.
     * @param array<string>|null $headingIds Markdown and GFM: the published id of each heading (carve#7116).
     * @param bool|null $abbreviations
     * @param bool $inlineFootnotes
     * @param bool $attributes
     * @param bool $fencedDivs
     *
     * @throws \MarkupCarve\Carve\CarveOptionError An editor adapter other than `generic` (C2-M-102).
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     *
     * @return \MarkupCarve\Carve\Import\ImportResult
     */
    public static function import(
        string $input,
        ImportFormat $format,
        array $options = [],
        bool $checksTree = true,
        bool $math = false,
        bool $highlight = false,
        ?array $headingIds = null,
        bool $fencedDivs = false,
        bool $attributes = false,
        bool $inlineFootnotes = false,
        ?bool $abbreviations = null,
    ): ImportResult {
        // C2-M-102: an editor adapter reads HTML only.
        if (($options['adapter'] ?? Adapter::Generic->value) !== Adapter::Generic->value) {
            throw new CarveOptionError('adapter', 'HTML only', OptionErrorReason::UnreadOption);
        }
        if (($options['listTable'] ?? false) === true) {
            throw new CarveOptionError('listTable', 'HTML only', OptionErrorReason::UnreadOption);
        }
        self::requireLibrary($format);
        // The Djot library breaks lines at LF and CRLF only; a lone CR becomes LF as in 0.1, keeping every offset.
        if ($format === ImportFormat::Djot && str_contains($input, "\r")) {
            $input = (string)preg_replace('/\r(?!\n)/', "\n", $input);
        }
        $sink = new Sink($input);
        $fixups = [];
        $assessments = [];
        $carrierState = ['fields' => [], 'hasRaw' => true, 'lists' => []];
        try {
            $html = $format === ImportFormat::Djot
                ? DjotHtml::html($input, $sink)
                : MarkdownHtml::html(
                    $input,
                    $format === ImportFormat::Gfm,
                    $sink,
                    $math,
                    $highlight,
                    $fencedDivs,
                    $attributes,
                    $inlineFootnotes,
                    $abbreviations ?? $format === ImportFormat::Gfm,
                );
        } catch (Exception|Error $e) {
            throw self::refused($format, $e);
        }
        if ($format === ImportFormat::Gfm && ($abbreviations ?? true)) {
            $html = GfmAbbreviations::tags($html);
        }
        $hasAbbreviations = ($abbreviations ?? $format === ImportFormat::Gfm) && str_contains($html, 'data-carve-abbreviations');
        // The library trees are cyclic; left to the collector they tax whatever the host runs next.
        gc_collect_cycles();
        $options = ['rawHtml' => true] + array_intersect_key($options, array_flip(['strictLosses', 'allowLosses', 'maxLosses']));

        try {
            return HtmlImporter::import(
                $html,
                $options,
                prepare: static function (HtmlNode $root) use ($format, $fencedDivs, $attributes, $sink, $input, &$carrierState): void {
                    $carrierState = self::prepareRoot($root, $format, $fencedDivs, $attributes, $sink, $input);
                },
                finish: static function (array $children) use (
                    $sink,
                    $format,
                    $math,
                    $hasAbbreviations,
                    $headingIds,
                    $input,
                    &$fixups,
                    &$carrierState,
                    $inlineFootnotes,
                    $attributes,
                ): array {
                    $finished = self::finishChildren(
                        $children,
                        $sink,
                        $format,
                        $math,
                        $hasAbbreviations,
                        $headingIds,
                        $input,
                        $fixups,
                        GfmAdmonitionCarriers::consumedAll($carrierState),
                    );
                    GfmAdmonitionCarriers::restoreFields($finished, $carrierState['fields']);
                    GfmDefinitionCarriers::restoreAttrs($finished, $carrierState['lists']);

                    return NoteKeys::respell($inlineFootnotes || $attributes ? MarkdownDialect::restoreNotes($finished) : $finished);
                },
                report: static function (array $diagnostics) use (&$fixups, &$assessments, $sink, $format): array {
                    return array_merge($assessments, $fixups, $sink->losses, self::withoutHtmlRanges($diagnostics, $format));
                },
                checksTree: $checksTree,
                gfmAbbreviationWords: $hasAbbreviations,
                markdownEdges: $format !== ImportFormat::Djot,
                djotTerminalBreak: $format === ImportFormat::Djot,
                commentEmptyTerms: true,
                djotImageAlt: $sink->djotAltCarrier,
                sourceForms: true,
                sourceText: $input,
                referenceTooltips: $format !== ImportFormat::Djot,
                assess: $sink->assessments === [] ? null : static function (
                    Document $document,
                    string $json,
                    array $diagnostics,
                ) use (
                    &$fixups,
                    &$assessments,
                    $sink,
                    $format,
                ): void {
                    $assessments = (new GfmAssessmentFinish())->finish(
                        $sink->assessments,
                        array_merge(self::withoutHtmlRanges($diagnostics, $format), $fixups),
                        $document,
                        $json,
                    );
                },
            );
        } catch (ImportInputError $e) {
            throw $e->withFrom($format);
        }
    }

    /**
     * A library failure as the refusal of this import; an importer's own refusal keeps its reason.
     */
    private static function refused(ImportFormat $format, Exception|Error $e): ImportInputError
    {
        if ($e instanceof ImportInputError) {
            return $e->withFrom($format);
        }

        return new ImportInputError($format, ImportInputReason::InvalidInput, $format->value . ': ' . $e->getMessage(), $e);
    }

    /**
     * The hub's own steps on the parsed HTML, before the HTML importer reads it.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $root
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format
     * @param bool $fencedDivs
     * @param bool $attributes
     * @param \MarkupCarve\Carve\Import\Hub\Sink $sink
     * @param string $input
     *
     * @return array{
     *     fields: array<string, \MarkupCarve\Carve\Ast\Generated\Admonition>,
     *     hasRaw: bool,
     *     lists: array<string, \MarkupCarve\Carve\Ast\Value\Attributes>
     * }
     */
    private static function prepareRoot(
        HtmlNode $root,
        ImportFormat $format,
        bool $fencedDivs,
        bool $attributes,
        Sink $sink,
        string $input,
    ): array {
        $sink->djotNestedLinks?->restore($root);
        if ($sink->djotNoteLikeMarkup) {
            Notes::settleDjot($root);
        }
        $lists = GfmDefinitionCarriers::prepare($root, $sink->raw, $format, $input);
        $carrierState = GfmAdmonitionCarriers::prepare($root, $sink->raw, $format, $input) + ['lists' => $lists];
        self::markTightLists($root);
        if ($fencedDivs || $attributes) {
            MarkdownDialect::prepare($root, $sink->markdownBody, $fencedDivs, $attributes);
        }
        if ($format === ImportFormat::Gfm) {
            self::looseTaskBoxes($root);
            self::githubAlerts($root);
        }

        return $carrierState;
    }

    /**
     * The hub's own steps on the children the HTML importer read: frontmatter, raw blocks, and the GFM restorations.
     *
     * @param array<mixed> $children
     * @param \MarkupCarve\Carve\Import\Hub\Sink $sink
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format
     * @param bool $math
     * @param bool $hasAbbreviations
     * @param array<string>|null $headingIds
     * @param string $input
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $fixups
     * @param bool $carriersOnly The GFM carrier pass consumed every raw placeholder.
     *
     * @return array<mixed>
     */
    private static function finishChildren(
        array $children,
        Sink $sink,
        ImportFormat $format,
        bool $math,
        bool $hasAbbreviations,
        ?array $headingIds,
        string $input,
        array &$fixups,
        bool $carriersOnly,
    ): array {
        $lead = $sink->frontmatterFormat === null ? []
            : [['type' => 'frontmatter', 'format' => $sink->frontmatterFormat, 'value' => $sink->frontmatter]];
        $children = self::fillBodies($children, $format, $sink, $math);
        if ($format === ImportFormat::Djot && $sink->djotNotePositions !== []) {
            $children = self::placeDjotNotes($children, $sink->djotNotePositions);
        }
        $comments = $format === ImportFormat::Gfm && !$carriersOnly && str_contains($input, '<!--');
        $children = array_merge(
            $lead,
            $carriersOnly || ($sink->raw->isEmpty() && !$comments)
                ? $children : self::restoreRaw($children, $sink->raw, $format === ImportFormat::Gfm),
        );
        if ($comments) {
            $children = (new GfmComments())->attachToLists((new GfmComments())->splitLines($children));
        }
        if ($format === ImportFormat::Gfm) {
            if ($sink->noteLabels !== []) {
                // carve#7172: each note and reference takes its definition's label as written, not the lower-cased id.
                NoteKeys::rename($children, $sink->noteLabels);
            }
            $children = GfmReferences::restore($children, $sink);
            $children = HeadingFragmentFixup::apply($children, $fixups);
        } elseif ($format === ImportFormat::Markdown) {
            $children = GfmReferences::restore($children, $sink);
        }
        if ($headingIds !== null) {
            $children = PublishedHeadingIds::apply($children, $headingIds, $format);
        }

        return $hasAbbreviations ? GfmAbbreviationResolution::resolve($children) : $children;
    }

    /**
     * @param array<mixed> $children
     * @param array<array{key: string, before: int}> $positions
     *
     * @return array<mixed>
     */
    private static function placeDjotNotes(array $children, array $positions): array
    {
        [$byKey, $blocks] = self::djotNoteMap($children);
        $ordered = array_values(array_filter(
            $positions,
            static fn (array $entry): bool => $entry['before'] <= $blocks && isset($byKey[$entry['key']]),
        ));
        if ($ordered === []) {
            return $children;
        }
        $moving = array_fill_keys(array_column($ordered, 'key'), true);
        $flowReferences = self::flowNoteReferences($children);
        $flow = [];
        $placed = 0;
        $passed = 0;
        foreach ($children as $node) {
            $type = is_array($node) ? ($node['type'] ?? null) : null;
            $key = is_array($node) ? ($node['key'] ?? null) : null;
            if ($type === 'footnote' && is_string($key) && isset($flowReferences[$key]) && !isset($moving[$key])) {
                $flow[] = $node;

                continue;
            }
            while (isset($ordered[$placed]) && $ordered[$placed]['before'] <= $passed) {
                $flow[] = $byKey[$ordered[$placed++]['key']];
            }
            if ($type === 'footnote' && is_string($key) && isset($moving[$key])) {
                continue;
            }
            if ($type !== 'footnote') {
                $passed++;
            }
            $flow[] = $node;
        }
        while (isset($ordered[$placed])) {
            $flow[] = $byKey[$ordered[$placed++]['key']];
        }

        return $flow;
    }

    /**
     * @param array<mixed> $children
     *
     * @return array{array<string, array<mixed>>, int}
     */
    private static function djotNoteMap(array $children): array
    {
        $byKey = [];
        $blocks = 0;
        foreach ($children as $node) {
            if (is_array($node) && ($node['type'] ?? null) === 'footnote' && is_string($node['key'] ?? null)) {
                $byKey[$node['key']] = $node;
            } else {
                $blocks++;
            }
        }

        return [$byKey, $blocks];
    }

    /**
     * A note referenced from the flow precedes unreferenced definitions at the end of that flow. A note first reached
     * from an authored note follows that definition instead.
     *
     * @param array<mixed> $children
     *
     * @return array<string, true>
     */
    private static function flowNoteReferences(array $children): array
    {
        $pending = [];
        foreach ($children as $node) {
            if (is_array($node) && ($node['type'] ?? null) !== 'footnote') {
                $pending[] = $node;
            }
        }
        $found = [];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (($node['type'] ?? null) === 'footnote_ref' && is_string($node['key'] ?? null)) {
                $found[$node['key']] = true;
            }
            foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
                if (is_array($child)) {
                    $pending[] = $child;
                }
            }
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError When the library of the format is not installed.
     *
     * @return void
     */
    public static function requireLibrary(ImportFormat $format): void
    {
        [$package, $class] = match ($format) {
            ImportFormat::Markdown, ImportFormat::Gfm => self::COMMONMARK,
            ImportFormat::Djot => self::DJOT,
            ImportFormat::Html, ImportFormat::Bbcode => ['', ''],
        };
        if ($class !== '' && !class_exists($class)) {
            throw new ImportInputError(
                $format,
                ImportInputReason::InvalidInput,
                $format->value . ' import requires the ' . $package . ' package: composer require ' . $package,
            );
        }
    }

    /**
     * Both libraries write a tight list's paragraphs bare and a loose list's in `<p>`; the HTML alone reads an item of
     * several blocks as loose (C2-M-033), so each list without an item paragraph gets `data-carve-tight`.
     * A tight Djot list has the mark already, since its attributed paragraphs are written in `<p>`.
     */
    private static function markTightLists(HtmlNode $root): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            foreach ($node->children as $child) {
                if ($child->isElement()) {
                    $pending[] = $child;
                }
            }
            unset($node->attrs[NoteParagraphs::TIGHT]);
            if ((!$node->isElement('ul') && !$node->isElement('ol')) || $node->has('data-carve-tight')) {
                continue;
            }
            $loose = false;
            foreach ($node->children as $item) {
                $paragraph = $item->isElement('li') ? $item->firstElement('p') : null;
                if ($paragraph !== null && !$paragraph->has(NoteParagraphs::TIGHT)) {
                    $loose = true;

                    break;
                }
            }
            if (!$loose) {
                $node->attrs['data-carve-tight'] = '';
            }
        }
    }

    /**
     * league/commonmark puts a loose task item's checkbox inside its first paragraph. The HTML importer reads task
     * state from an immediate item child, so carry the checkbox to that position without changing the paragraph.
     */
    private static function looseTaskBoxes(HtmlNode $root): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            foreach ($node->children as $child) {
                if ($child->isElement()) {
                    $pending[] = $child;
                }
            }
            if (!$node->isElement('li')) {
                continue;
            }
            foreach ($node->children as $at => $child) {
                if ($child->isBlank()) {
                    continue;
                }
                if (!$child->isElement('p')) {
                    break;
                }
                $box = $child->children[0] ?? null;
                if ($box?->isCheckbox()) {
                    array_shift($child->children);
                    $after = $child->children[0] ?? null;
                    if ($after?->isText() && str_starts_with($after->name, ' ')) {
                        $after->name = substr($after->name, 1);
                    }
                    $box->parent = $node;
                    array_splice($node->children, $at, 0, [$box]);
                }

                break;
            }
        }
    }

    /**
     * A GitHub alert, a top-level quote that `AlertQuotes` marked and whose first line is `[!KIND]` alone, is the
     * admonition the 0.1 importer made of it (C2-A-066).
     */
    private static function githubAlerts(HtmlNode $root): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            foreach ($node->children as $child) {
                if ($child->isElement()) {
                    $pending[] = $child;
                }
            }
            if (!$node->isElement('blockquote')) {
                continue;
            }
            $marked = isset($node->attrs[AlertQuotes::MARK]);
            unset($node->attrs[AlertQuotes::MARK]);
            $alert = $marked && $node->attrs === [] ? self::alertMarker($node) : null;
            if ($alert === null) {
                continue;
            }
            [$first, $lead, $marker, $kind] = $alert;
            $lead->name = substr($lead->name, strlen($marker));
            if ($lead->name === '') {
                array_shift($first->children);
            }
            $blank = true;
            foreach ($first->children as $child) {
                $blank = $blank && $child->isText() && trim($child->name) === '';
            }
            if ($blank) {
                $node->children = array_values(array_filter($node->children, static fn (HtmlNode $c): bool => $c !== $first));
            }
            $node->name = 'aside';
            $node->attrs['class'] = 'admonition ' . $kind;
        }
    }

    /**
     * The quote's first paragraph, the text that leads it with the marker, the marker and the alert kind.
     *
     * @return array{0: \MarkupCarve\Carve\Import\HtmlNode, 1: \MarkupCarve\Carve\Import\HtmlNode, 2: string, 3: string}|null
     */
    private static function alertMarker(HtmlNode $quote): ?array
    {
        $first = null;
        foreach ($quote->children as $child) {
            if (!($child->isText() && trim($child->name) === '')) {
                $first = $child;

                break;
            }
        }
        $lead = $first !== null && $first->isElement('p') ? ($first->children[0] ?? null) : null;
        if ($first === null || $lead === null || !$lead->isText() || preg_match('/^\[!([A-Z]+)\][ \t]*(?:\n|$)/', $lead->name, $m) !== 1) {
            return null;
        }
        $kind = self::ALERT_KINDS[$m[1]] ?? null;

        return $kind === null ? null : [$first, $lead, $m[0], $kind];
    }

    /**
     * carve-js#5935: math glued to a code span has no spelling, so the import keeps 0.1's braced comment between them.
     *
     * @param array<mixed> $nodes
     *
     * @return array<mixed>
     */
    private static function separateMathFromCode(array $nodes): array
    {
        $result = [];
        $previous = null;
        foreach ($nodes as $node) {
            if (is_array($node) && is_array($node['children'] ?? null)) {
                $node['children'] = self::separateMathFromCode($node['children']);
            }
            if (is_array($node) && ($node['type'] ?? null) === 'code' && ($previous['type'] ?? null) === 'math') {
                $result[] = ['type' => 'comment', 'form' => 'braced', 'value' => ''];
            }
            $result[] = $node;
            $previous = is_array($node) ? $node : null;
        }

        return $result;
    }

    /**
     * @param array<mixed> $children
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format
     * @param \MarkupCarve\Carve\Import\Hub\Sink $sink
     * @param bool $math
     *
     * @return array<mixed>
     */
    private static function fillBodies(array $children, ImportFormat $format, Sink $sink, bool $math): array
    {
        $children = self::commentEmptyBodies($children, $format === ImportFormat::Djot ? self::DJOT_EMPTY_BODIES : self::EMPTY_BODIES);
        if ($math) {
            $children = self::separateMathFromCode($children);
        }

        return $sink->djotSpaceMarker === null ? $children : DjotCommentSpaces::restore($children, $sink->djotSpaceMarker);
    }

    /**
     * C2-A-186, C2-W-057: a parsed item or description is never empty; its empty spelling is a marker plus a comment.
     * An item the library left empty (`-`, or one whose only content was dropped) takes that comment.
     *
     * @param array<mixed> $nodes
     * @param array<string> $types
     *
     * @return array<mixed>
     */
    public static function commentEmptyBodies(array $nodes, array $types = self::EMPTY_BODIES): array
    {
        foreach ($nodes as $i => $node) {
            if (!is_array($node) || !is_array($node['children'] ?? null)) {
                continue;
            }
            if ($node['children'] === [] && in_array($node['type'] ?? null, $types, true)) {
                $node['children'] = [['type' => 'comment', 'form' => 'line', 'value' => '']];
            } else {
                $node['children'] = self::commentEmptyBodies($node['children'], $types);
            }
            $nodes[$i] = $node;
        }

        return $nodes;
    }

    /**
     * C2-M-065: each placeholder comment back to the raw block it stands for, with its format. A raw block after text
     * in a tight list item reaches the tree as inline raw content, and stays inline.
     *
     * @param array<mixed> $nodes
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param bool $gfm carve#7096: a GFM comment block becomes a Carve comment.
     *
     * @return array<mixed>
     */
    private static function restoreRaw(array $nodes, RawPlaceholders $raw, bool $gfm = false): array
    {
        foreach ($nodes as $i => $node) {
            if (!is_array($node)) {
                continue;
            }
            $value = $node['value'] ?? null;
            $type = $node['type'] ?? null;
            $kept = null;
            if (($type === 'raw_block' || $type === 'raw_inline') && is_string($value)) {
                $kept = $raw->fromComment($value, $type === 'raw_block');
            }
            $comment = $gfm ? (new GfmComments())->native($node, $kept) : null;
            if ($comment !== null) {
                $nodes[$i] = $comment;

                continue;
            }
            if ($kept !== null) {
                $text = str_ends_with($kept['value'], "\n") ? substr($kept['value'], 0, -1) : $kept['value'];
                $node['format'] = $kept['format'];
                $node['value'] = $type === 'raw_block' ? $text . "\n" : $text;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node = self::restoredChildren($node, $node['children'], $raw, $gfm);
            }
            $nodes[$i] = $node;
        }

        return $nodes;
    }

    /**
     * @param array<mixed> $node
     * @param array<mixed> $children
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param bool $gfm
     *
     * @return array<mixed>
     */
    private static function restoredChildren(array $node, array $children, RawPlaceholders $raw, bool $gfm): array
    {
        $type = $node['type'] ?? null;
        $children = $type === 'list_item' ? self::splitBlockPlaceholders($children, $raw, $gfm) : $children;
        $children = self::restoreRaw($children, $raw, $gfm);
        $first = $children[array_key_first($children) ?? 0] ?? null;
        if ($gfm && $type === 'paragraph' && count($children) === 1 && is_array($first) && ($first['type'] ?? null) === 'comment') {
            return ['form' => 'line'] + $first;
        }
        $node['children'] = $children;

        return $node;
    }

    /**
     * carve#7129: a tight list item renders its paragraph without `<p>`, so an HTML block that interrupts it
     * (CommonMark 4.6) reaches the tree inside the paragraph. Its placeholder splits the paragraph again, as 0.1 wrote it.
     *
     * @param array<mixed> $children
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param bool $gfm A GFM line comment stays in the paragraph (carve#7096).
     *
     * @return array<mixed>
     */
    private static function splitBlockPlaceholders(array $children, RawPlaceholders $raw, bool $gfm = false): array
    {
        $result = [];
        foreach ($children as $child) {
            $inlines = is_array($child) && ($child['type'] ?? null) === 'paragraph' ? $child['children'] ?? null : null;
            $splits = is_array($inlines)
                && array_filter($inlines, static fn ($inline): bool => self::blockPlaceholder($inline, $raw) !== null);
            if (!$splits) {
                $result[] = $child;

                continue;
            }
            $run = [];
            $inlines = array_values($inlines);
            foreach ($inlines as $at => $inline) {
                $placeholder = self::blockPlaceholder($inline, $raw);
                $lineComment = $placeholder !== null && $gfm && self::lineComment($placeholder, $raw);
                if ($placeholder === null || $lineComment) {
                    $run[] = $inline;
                    // A line comment runs to the end of its line; the 0.1 importer wrote the next line below it.
                    $next = $inlines[$at + 1] ?? null;
                    if ($lineComment && is_array($next) && !in_array($next['type'] ?? null, ['soft_break', 'hard_break'], true)) {
                        $run[] = ['type' => 'soft_break'];
                    }

                    continue;
                }
                $result = self::flushRun($result, $child, $run);
                $run = [];
                $result[] = ['type' => 'raw_block', 'format' => 'html', 'value' => $placeholder];
            }
            $result = self::flushRun($result, $child, $run);
        }

        return $result;
    }

    /**
     * @param string $placeholder
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     */
    private static function lineComment(string $placeholder, RawPlaceholders $raw): bool
    {
        $kept = $raw->fromComment($placeholder, true);

        return ((new GfmComments())->native(['type' => 'raw_block'], $kept)['form'] ?? null) === 'line';
    }

    /**
     * The block placeholder an inline raw node holds, with its line ending.
     *
     * @param mixed $node
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     *
     * @return string|null
     */
    private static function blockPlaceholder(mixed $node, RawPlaceholders $raw): ?string
    {
        if (!is_array($node) || ($node['type'] ?? null) !== 'raw_inline' || !is_string($node['value'] ?? null)) {
            return null;
        }
        $value = $node['value'] . "\n";

        return $raw->fromComment($value, true) !== null ? $value : null;
    }

    /**
     * @param array<mixed> $result
     * @param array<mixed> $paragraph
     * @param array<mixed> $run
     *
     * @return array<mixed>
     */
    private static function flushRun(array $result, array $paragraph, array $run): array
    {
        $isBreak = static fn ($node): bool => is_array($node) && in_array($node['type'] ?? null, ['soft_break', 'hard_break'], true);
        while ($run !== [] && $isBreak($run[0])) {
            array_shift($run);
        }
        while ($run !== [] && $isBreak(end($run))) {
            array_pop($run);
        }
        if ($run !== []) {
            $result[] = ['children' => $run] + $paragraph;
        }

        return $result;
    }

    /**
     * The libraries' own line breaks are no whitespace of the input, and the findings name no range of the
     * intermediate HTML.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function withoutHtmlRanges(array $diagnostics, ImportFormat $format): array
    {
        // Djot itself reads a line break in an attribute value as a space.
        $authored = $format !== ImportFormat::Djot;
        $out = [];
        foreach ($diagnostics as $d) {
            if ($d->code === 'import-whitespace-normalized' && !($authored && str_starts_with($d->message, Attrs::VALUE_REPORT))) {
                continue;
            }
            $out[] = $d->range === null || !str_starts_with($d->code, 'import-') ? $d
                : new Diagnostic($d->code, $d->severity, $d->channel, $d->message, $d->path, null, $d->file, $d->foreignType);
        }

        return $out;
    }
}

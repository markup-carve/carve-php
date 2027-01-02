<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Error;
use Exception;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\Hub\ByteOrderMark;
use MarkupCarve\Carve\Import\Hub\DjotHtml;
use MarkupCarve\Carve\Import\Hub\FenceMetaLosses;
use MarkupCarve\Carve\Import\Hub\GfmAbbreviationResolution;
use MarkupCarve\Carve\Import\Hub\GfmAbbreviations;
use MarkupCarve\Carve\Import\Hub\GfmAdmonitionCarriers;
use MarkupCarve\Carve\Import\Hub\GfmAssessmentFinish;
use MarkupCarve\Carve\Import\Hub\GfmComments;
use MarkupCarve\Carve\Import\Hub\GfmDefinitionCarriers;
use MarkupCarve\Carve\Import\Hub\GfmReferences;
use MarkupCarve\Carve\Import\Hub\JoinedRuns;
use MarkupCarve\Carve\Import\Hub\MarkdownDialect;
use MarkupCarve\Carve\Import\Hub\MarkdownHtml;
use MarkupCarve\Carve\Import\Hub\NoteKeys;
use MarkupCarve\Carve\Import\Hub\Sink;
use MarkupCarve\Carve\Option\Adapter;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\OptionErrorReason;

/**
 * Markdown, GFM and Djot import through the HTML hub (ruling of 17 November): a library renders HTML and the HTML
 * importer reads it. The hub only adds what the library HTML cannot carry on its own.
 *
 * @internal
 */
final class HubImporter
{
    use HubImporterBodies;

    /**
     * Marks a `<p>` that does not make its list loose. Djot import reads it too, so it cannot sit in a class that
     * needs league/commonmark.
     *
     * @var string
     */
    public const TIGHT_PARAGRAPH = 'data-carve-import-tight';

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
     * @param \MarkupCarve\Carve\Option\ImportFormat $format Markdown, GFM or Djot.
     * @param array<string, mixed> $options `strictLosses` (C2-M-082), `allowLosses` and `maxLosses` (C2-H-204, C2-H-205).
     * @param bool $checksTree Internal: as `HtmlImporter::import()`.
     * @param bool $math Enable dollar math for Markdown/GFM.
     * @param bool $highlight Enable the optional GFM highlight dialect.
     * @param bool $superscript
     * @param array<string>|null $headingIds Markdown and GFM: the published id of each heading (carve#7116).
     * @param bool|null $abbreviations
     * @param bool $inlineFootnotes
     * @param bool $attributes
     * @param bool $fencedDivs
     * @param \MarkupCarve\Carve\Import\AuthoredFragments $authored Internal: takes the destinations whose fragment changes.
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
        bool $superscript = false,
        ?array $headingIds = null,
        bool $fencedDivs = false,
        bool $attributes = false,
        bool $inlineFootnotes = false,
        ?bool $abbreviations = null,
        AuthoredFragments $authored = new AuthoredFragments(),
    ): ImportResult {
        // C2-M-102: an editor adapter reads HTML only.
        if (($options['adapter'] ?? Adapter::Generic->value) !== Adapter::Generic->value) {
            throw new CarveOptionError('adapter', 'HTML only', OptionErrorReason::UnreadOption);
        }
        if (($options['listTable'] ?? false) === true) {
            throw new CarveOptionError('listTable', 'HTML only', OptionErrorReason::UnreadOption);
        }
        self::requireLibrary($format);
        (new DomRequirement())->check($format);
        // The Djot library breaks lines at LF and CRLF only; a lone CR becomes LF as in 0.1, keeping every offset.
        if ($format === ImportFormat::Djot && str_contains($input, "\r")) {
            $input = (string)preg_replace('/\r(?!\n)/', "\n", $input);
        }
        $mark = new ByteOrderMark($input, $format !== ImportFormat::Djot);
        $input = $mark->text;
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
                    $superscript,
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
            $result = HtmlImporter::import(
                $html,
                $options,
                prepare: static function (HtmlNode $root) use ($format, $fencedDivs, $attributes, $sink, $input, &$carrierState): void {
                    $carrierState = self::prepareRoot($root, $format, $fencedDivs, $attributes, $sink, $input);
                },
                finish: static function (array $children) use (
                    $sink,
                    $format,
                    $hasAbbreviations,
                    $headingIds,
                    $input,
                    &$fixups,
                    &$carrierState,
                    $inlineFootnotes,
                    $attributes,
                    $authored,
                ): array {
                    $finished = self::finishChildren(
                        $children,
                        $sink,
                        $format,
                        $hasAbbreviations,
                        $headingIds,
                        $input,
                        GfmAdmonitionCarriers::consumedAll($carrierState),
                    );
                    GfmAdmonitionCarriers::restoreFields($finished, $carrierState['fields']);
                    GfmDefinitionCarriers::restoreAttrs($finished, $carrierState['lists']);
                    if ($inlineFootnotes || $attributes) {
                        $finished = MarkdownDialect::restoreNotes($finished);
                    }

                    return NoteKeys::respell(HeadingFragmentFixup::apply($finished, $format, $fixups, $authored));
                },
                report: static function (array $diagnostics) use (&$fixups, &$assessments, $sink, $format, $input, $mark): array {
                    $located = [...(new FenceMetaLosses($sink))->losses($input), ...$sink->excessCells->losses($input)];
                    usort($located, static fn (Diagnostic $a, Diagnostic $b): int => $a->sourceLine <=> $b->sourceLine);

                    return $mark->placed(array_merge(
                        $assessments,
                        $fixups,
                        $sink->losses,
                        $located,
                        self::withoutHtmlRanges($diagnostics, $format),
                    ));
                },
                checksTree: $checksTree,
                gfmAbbreviationWords: $hasAbbreviations,
                markdownEdges: $format !== ImportFormat::Djot,
                djotTerminalBreak: $format === ImportFormat::Djot,
                throughHub: true,
                djotImageAlt: $sink->djotAltCarrier,
                djotNoteCarrier: $sink->djotNoteCarrier,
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

            return $result;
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
     * @param \MarkupCarve\Carve\Option\ImportFormat $format
     * @param bool $fencedDivs
     * @param bool $attributes
     * @param \MarkupCarve\Carve\Import\Hub\Sink $sink
     * @param string $input
     *
     * @return array{
     *     fields: array<string, \MarkupCarve\Carve\Ast\Node\Admonition>,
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
            $sink->dialect->prepare($root, $sink->markdownBody, $fencedDivs, $attributes);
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
     * @param \MarkupCarve\Carve\Option\ImportFormat $format
     * @param bool $hasAbbreviations
     * @param array<string>|null $headingIds
     * @param string $input
     * @param bool $carriersOnly The GFM carrier pass consumed every raw placeholder.
     *
     * @return array<mixed>
     */
    private static function finishChildren(
        array $children,
        Sink $sink,
        ImportFormat $format,
        bool $hasAbbreviations,
        ?array $headingIds,
        string $input,
        bool $carriersOnly,
    ): array {
        $lead = $sink->frontmatterFormat === null ? []
            : [['type' => 'frontmatter', 'format' => $sink->frontmatterFormat, 'value' => $sink->frontmatter]];
        $children = self::fillBodies($children, $format, $sink);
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
        }
        if ($format === ImportFormat::Gfm || $format === ImportFormat::Markdown) {
            $children = GfmReferences::restore($children, $sink);
        }
        if (strpbrk($input, '`$') !== false || str_contains($input, '<code>')) {
            // Before the fixup, whose diagnostics hold paths into the finished tree.
            (new JoinedRuns())->separate($children);
        }
        if ($headingIds !== null) {
            $children = PublishedHeadingIds::apply($children, $headingIds, $format);
        }
        if ($format === ImportFormat::Djot && str_contains($input, '%%')) {
            (new NestedHeadingReferences($sink->djotAuthoredReferenceKeys))->apply($children);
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
     * @param \MarkupCarve\Carve\Option\ImportFormat $format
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
            unset($node->attrs[self::TIGHT_PARAGRAPH]);
            if ((!$node->isElement('ul') && !$node->isElement('ol')) || $node->has('data-carve-tight')) {
                continue;
            }
            $loose = false;
            foreach ($node->children as $item) {
                $paragraph = $item->isElement('li') ? $item->firstElement('p') : null;
                if ($paragraph !== null && !$paragraph->has(self::TIGHT_PARAGRAPH)) {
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
}

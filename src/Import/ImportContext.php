<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Closure;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\OffsetRange;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\ImportTables;
use SplObjectStorage;
use WeakMap;

/**
 * The state of one import: the option, the diagnostics record (C2-M-080) and what the first passes collect.
 *
 * @internal
 */
final class ImportContext
{
    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $diagnostics = [];

    /**
     * The notes of the footnote section by the id of their item (C2-H-089).
     *
     * @var array<string, \MarkupCarve\Carve\Import\NoteEntry>
     */
    public array $notes = [];

    /**
     * @var array<array<string, mixed>>
     */
    public array $footnotes = [];

    /**
     * C2-H-187: the abbreviation definitions read from templates, by key.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $abbreviations = [];

    public bool $gfmAbbreviationWords = false;

    /**
     * The templates that stand where a render writes them, with the definitions each holds.
     *
     * @var \SplObjectStorage<\MarkupCarve\Carve\Import\HtmlNode, array<array<string, mixed>>>
     */
    public SplObjectStorage $templates;

    /**
     * C2-H-217: the ordinals of the accepted snippet carriers.
     *
     * @var array<int|string, true>
     */
    public array $snippetOrdinals = [];

    /**
     * Told of each element whose snippet carrier is accepted.
     *
     * @var (\Closure(\MarkupCarve\Carve\Import\HtmlNode): void)|null
     */
    public ?Closure $onSnippetUse = null;

    /**
     * C2-H-191: one rebuilt definition per reference key.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $definitions = [];

    /**
     * C2-H-198: the keys whose first element is an `<a>` with an `href` of the form `#ID`.
     *
     * @var array<string, true>
     */
    public array $anchorKeys = [];

    /**
     * The elements whose reference form needs read-back or whose key fits no definition label.
     *
     * @var array<int, \MarkupCarve\Carve\Import\HtmlNode>
     */
    public array $referenceForms = [];

    /**
     * C2-H-225: what `data-carve-ref-attrs` gave each key's definition.
     */
    public ReferenceAttrs $referenceAttrs;

    public ?string $rootLang = null;

    public ?string $rootDir = null;

    /**
     * C2-M-112: a table with a cell of blocks becomes a list table.
     */
    public bool $listTable = false;

    /**
     * The caller's CSS alignment values and their Carve classes.
     */
    public ?HtmlAlignmentClasses $alignmentClasses = null;

    /**
     * CommonMark strips spaces and tabs at a block's edges, not U+000C; a GFM table cell strips it (carve#7076).
     */
    public bool $markdownEdges = false;

    /**
     * A terminal Djot backslash is a hard break, even where HTML import trims a final br.
     */
    public bool $djotTerminalBreak = false;

    /**
     * The BBCode import reads a line break in a cell as a space.
     */
    public bool $spacedCellBreaks = false;

    /**
     * A resolved reference use carries its definition's title as `tooltip`, as the Markdown and GFM hub reads it (C2-A-106).
     */
    public bool $referenceTooltips = false;

    /**
     * The elements with a reported line break in a value, by object id and attribute name.
     *
     * @var array<int, array<string, \MarkupCarve\Carve\Import\HtmlNode>>
     */
    public array $joinedValues = [];

    /**
     * Djot, Markdown and GFM through the hub: an empty term keeps an empty line comment, as an empty item does
     * (C2-A-186), and a dropped empty heading is reported.
     */
    public bool $throughHub = false;

    /**
     * A line of an alt text opens as a list item does, which the writer does not escape (carve#7523).
     */
    public bool $altMarker = false;

    public ?string $djotImageAlt = null;

    public ?string $djotNoteCarrier = null;

    /**
     * Parsed HTML nodes plus covered slots charged as the table reader builds cells.
     */
    public ?HtmlNodeBudget $nodeBudget = null;

    /**
     * A stanza of a line block is read: a line end inside an inline element splits the element (carve#7425).
     */
    public bool $splitLines = false;

    public bool $captionRole = false;

    public bool $autolink = false;

    public ?SourceAnchorMatches $reportRanges = null;

    /**
     * Earliest source token for each HTML root reported by this import.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, int>
     */
    private WeakMap $htmlOwnerStarts;

    /**
     * Whether a node holds a key `Breaks::strip()` removes again (`Breaks::SOURCE`, `Breaks::FALLBACK`).
     */
    public bool $breakSources = false;

    /**
     * Whether the import made a figure group (`FigureGroups::SOURCE`).
     */
    public bool $figureGroups = false;

    /**
     * @param bool $rawHtml
     * @param array<string, string> $labels
     * @param \MarkupCarve\Carve\Import\CopyBudget $copyBudget
     */
    public function __construct(public readonly bool $rawHtml, public readonly array $labels, public CopyBudget $copyBudget)
    {
        $this->templates = new SplObjectStorage();
        $this->htmlOwnerStarts = new WeakMap();
        $this->referenceAttrs = new ReferenceAttrs($this);
    }

    private function firstSourceStart(HtmlNode $node, HtmlNode $scope): ?int
    {
        $first = $node->sourceStart >= 0 && $this->sourceStartWithinAncestors($scope, $node->sourceStart)
            ? $node->sourceStart : null;
        foreach ($node->children as $child) {
            $start = $this->firstSourceStart($child, $scope);
            if ($start !== null) {
                $first = min($first ?? $start, $start);
            }
        }

        return $first;
    }

    private function sourceStartWithinAncestors(HtmlNode $node, int $start): bool
    {
        for ($parent = $node->parent; $parent !== null; $parent = $parent->parent) {
            if (
                $parent->sourceStart >= 0
                && $start < $parent->sourceStart
                && !in_array($parent->tag(), ['html', 'head', 'body'], true)
            ) {
                return false;
            }
            if ($parent->sourceEnd >= 0 && $start >= $parent->sourceEnd) {
                return false;
            }
        }

        return true;
    }

    private function nextSourceStart(HtmlNode $node, int $after): ?int
    {
        $next = $node->sourceStart >= $after ? $node->sourceStart : null;
        foreach ($node->children as $child) {
            $candidate = $this->nextSourceStart($child, $after);
            if ($candidate !== null) {
                $next = min($next ?? $candidate, $candidate);
            }
        }

        return $next;
    }

    private function lastSourceEnd(HtmlNode $node): ?int
    {
        $end = $node->sourceEnd >= 0 ? $node->sourceEnd : null;
        foreach ($node->children as $child) {
            $childEnd = $this->lastSourceEnd($child);
            if ($childEnd !== null) {
                $end = max($end ?? $childEnd, $childEnd);
            }
        }

        return $end;
    }

    private function impliedEnd(HtmlNode $node, int $start): ?int
    {
        $current = $node;
        $end = null;
        while ($current->parent !== null) {
            $parent = $current->parent;
            $found = false;
            foreach ($parent->children as $sibling) {
                if ($sibling === $current) {
                    $found = true;

                    continue;
                }
                $candidate = $found ? $this->nextSourceStart($sibling, $start) : null;
                if ($candidate !== null) {
                    $end = min($end ?? $candidate, $candidate);
                }
            }
            $close = $parent->sourceCloseStart >= 0 ? $parent->sourceCloseStart : $parent->sourceEnd;
            if ($close >= $start) {
                $end = min($end ?? $close, $close);
            }
            if ($parent->sourceCloseStart >= $start) {
                break;
            }
            $current = $parent;
        }

        $contentEnd = $this->lastSourceEnd($node);

        return $contentEnd === null ? $end : max($end ?? $contentEnd, $contentEnd);
    }

    /**
     * C2-M-081: an inserted element begins at the token that caused the parser to insert it.
     */
    public function report(HtmlNode $node, string $code, string $message, ?HtmlNode $block = null): void
    {
        $severity = Severity::from(ImportTables::CODES[$code] ?? Severity::Warning->value);
        $range = $this->reportRanges?->reportRange($node);
        $start = $range['start'] ?? $node->sourceStart;
        $end = $range['end'] ?? $node->sourceEnd;
        if ($node->isElement('html') && $start >= 0) {
            $this->htmlOwnerStarts[$node] ??= min($start, $this->firstSourceStart($node, $node) ?? $start);
            $start = $this->htmlOwnerStarts[$node];
        }
        if ($start < 0 && $node->isElement()) {
            $candidate = $this->firstSourceStart($node, $node);
            if ($candidate !== null) {
                $start = $candidate;
                $end = $this->impliedEnd($node, $start) ?? $end;
                $start = $this->reportRanges?->cloneStart($node, $start) ?? $start;
            }
        }
        if ($start < 0 && $block !== null) {
            [$start, $end] = [$block->sourceStart, $block->sourceEnd];
        }
        $this->diagnostics[] = new Diagnostic(
            new RecordCode(
                $code,
            ),
            $severity,
            Channel::RenderLoss,
            $message,
            range: (new OffsetRange())($start, $end),
            foreignType: $node->tag(),
        );
    }

    /**
     * C2-M-009: a carrier that `html.md` ignores.
     */
    public function ignoredCarrier(HtmlNode $node, string $name, string $reason): void
    {
        $this->report($node, 'import-carrier-ignored', 'Carrier ' . $name . ' ignored: ' . $reason);
    }
}

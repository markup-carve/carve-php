<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Import\Hub\AlertQuotes;
use MarkupCarve\Carve\Import\Hub\DjotCommentSpaces;
use MarkupCarve\Carve\Import\Hub\GfmComments;
use MarkupCarve\Carve\Import\Hub\RawPlaceholders;
use MarkupCarve\Carve\Import\Hub\Sink;
use MarkupCarve\Carve\Option\ImportFormat;

/**
 * A cohesive part of the hub importer.
 *
 * @internal
 */
trait HubImporterBodies
{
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
     * carve-js#5935, carve#8604: code glued to math or raw HTML joins its run, so the import keeps 0.1's braced comment
     * between them.
     *
     * @param array<mixed> $nodes
     *
     * @return array<mixed>
     */
    private static function separateRuns(array $nodes): array
    {
        $result = [];
        $previous = null;
        foreach ($nodes as $node) {
            if (is_array($node) && is_array($node['children'] ?? null)) {
                $node['children'] = self::separateRuns($node['children']);
            }
            if (is_array($node) && is_array($previous) && self::runsJoin($previous, $node)) {
                $result[] = ['type' => 'comment', 'form' => 'braced', 'value' => ''];
            }
            $result[] = $node;
            $previous = $node;
        }

        return $result;
    }

    /**
     * Two code spans stay together, as C2-W-112 rules; a written attribute block already parts two runs.
     *
     * @param array<mixed> $before
     * @param array<mixed> $node
     */
    private static function runsJoin(array $before, array $node): bool
    {
        $joins = match ($before['type'] ?? null) {
            'math' => in_array($node['type'] ?? null, ['code', 'raw_inline'], true),
            'code' => ($node['type'] ?? null) === 'raw_inline',
            default => false,
        };

        return $joins && ($before['attrs'] ?? []) === [] && !isset($before['lang']) && !isset($before['dir']);
    }

    /**
     * @param array<mixed> $children
     * @param \MarkupCarve\Carve\Option\ImportFormat $format
     * @param \MarkupCarve\Carve\Import\Hub\Sink $sink
     *
     * @return array<mixed>
     */
    private static function fillBodies(array $children, ImportFormat $format, Sink $sink): array
    {
        $children = self::commentEmptyBodies($children, $format === ImportFormat::Djot ? self::DJOT_EMPTY_BODIES : self::EMPTY_BODIES);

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
     * @param \MarkupCarve\Carve\Option\ImportFormat $format
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function withoutHtmlRanges(array $diagnostics, ImportFormat $format): array
    {
        // Djot itself reads a line break in an attribute value as a space.
        $authored = $format !== ImportFormat::Djot;
        $out = [];
        foreach ($diagnostics as $d) {
            if ($d->code->value === 'import-whitespace-normalized' && !($authored && str_starts_with($d->message, Attrs::VALUE_REPORT))) {
                continue;
            }
            $out[] = $d->range === null || !str_starts_with($d->code->value, 'import-') ? $d
                : new Diagnostic(
                    new RecordCode($d->code->value),
                    $d->severity,
                    $d->channel,
                    $d->message,
                    $d->path,
                    null,
                    $d->file,
                    $d->foreignType,
                );
        }

        return $out;
    }
}

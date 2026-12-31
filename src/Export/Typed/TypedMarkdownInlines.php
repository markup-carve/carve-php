<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Export\MarkdownSyntax;
use MarkupCarve\Carve\Export\SeparatedStarText;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;

/**
 * Readonly inline lists as Markdown, the output of Markdown::inlines() for the kinds the readonly export covers: the
 * underscore pairing and autolink views, the delimiter runs and their flanking fallbacks.
 *
 * @internal
 */
final class TypedMarkdownInlines
{
    use SeparatedStarText;

    /**
     * Above 0 while the children of an inline node are written.
     */
    private int $level = 0;

    /**
     * @var array<int, array<int, true>>|null
     */
    private ?array $underscorePairs = null;

    private bool $underscoreFree = false;

    /**
     * @var array<string>
     */
    private array $open = [];

    /**
     * Inside a table cell, a heading or a title line: a hard break is `<br>` and a soft break a space.
     */
    public int $singleLine = 0;

    private bool $htmlBoundary = false;

    private bool $starSeparated = false;

    /**
     * The children of the innermost star run written as delimiters.
     *
     * @var array<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private ?array $starChildren = null;

    private bool $combinedStrong = false;

    /**
     * @var array<int, array<int, true>>|null
     */
    private ?array $autolinks = null;

    private bool $autolinkLine = false;

    private int $abbrDepth = 0;

    /**
     * @var array<int, array<\MarkupCarve\Carve\Ast\Node\Link>> Object id of a text => the refused links it stands for.
     */
    private array $refused = [];

    /**
     * Inside a line of a line block, whose spaces keep their columns (C2-H-043).
     */
    private bool $verse = false;

    private TypedMarkdownNodes $nodes;

    private TypedMarkdownUnderscores $underscores;

    private TypedMarkdownAutolinks $autolinkLines;

    /**
     * The profile of the export, unless it admits everything.
     */
    public ?TypedExportProfile $profile = null;

    public function __construct(
        private TypedMarkdownRun $run,
        private TypedMarkdownLeaves $leaves,
        private TypedExporters $exporters,
    ) {
        $this->nodes = $run->nodes;
        $this->underscores = new TypedMarkdownUnderscores($run->nodes);
        $this->autolinkLines = new TypedMarkdownAutolinks($run->nodes);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     */
    public function inlines(array $list): string
    {
        $this->run->enter();
        $authored = $list;
        $list = $this->withoutRefusedLinks($list);
        $inside = $this->level > 0;
        $previousPairs = $this->underscorePairs;
        $freeRoot = !$this->underscoreFree && $this->enterUnderscorePairs($list, $inside);
        $previousAutolinks = $this->autolinks;
        $autolinkRoot = $this->enterAutolinkLine($list);
        if (!$autolinkRoot && $this->autolinkLine && $list !== $authored) {
            $this->autolinks = ($this->autolinkLines->escapes($list) ?? []) + ($previousAutolinks ?? []);
        }
        $this->level++;
        try {
            [$out, $lastBreak] = $this->written($list, $inside);
        } finally {
            $this->level--;
            $this->run->depth--;
            $this->underscorePairs = $previousPairs;
            $this->autolinks = $previousAutolinks;
            if ($freeRoot) {
                $this->underscoreFree = false;
            }
            if ($autolinkRoot) {
                $this->autolinkLine = false;
                $this->autolinks = null;
            }
        }

        return $lastBreak < 0 ? $out : MarkdownSyntax::terminalBreak($out, $lastBreak);
    }

    /**
     * C2-H-163: a refused link outside any other is its text, which is one text with the text beside it.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function withoutRefusedLinks(array $list): array
    {
        if ($this->profile === null || $this->run->linkDepth > 0) {
            return $list;
        }
        $out = [];
        $text = null;
        $links = [];
        foreach ($list as $node) {
            $isRefused = $node instanceof Link && $this->isResolved($node) && $this->profile->refuses($node);
            if ($isRefused) {
                $links[] = $node;
                if ($text === null) {
                    $last = end($out);
                    $text = $last instanceof Text ? $last->value : '';
                    if ($last instanceof Text) {
                        array_pop($out);
                    }
                }
                $text .= $this->profile->inlineText($node);
            } elseif ($text !== null && $node instanceof Text) {
                $text .= $node->value;
            } else {
                if ($text !== null) {
                    $out[] = $this->refusedText($text, $links);
                    $text = null;
                    $links = [];
                }
                $out[] = $node;
            }
        }
        if ($text !== null) {
            $out[] = $this->refusedText($text, $links);
        }

        return $out;
    }

    /**
     * @param string $text
     * @param array<\MarkupCarve\Carve\Ast\Node\Link> $links The links it stands for, which are reported where it is written.
     */
    private function refusedText(string $text, array $links): Text
    {
        $node = new Text($text);
        $this->refused[spl_object_id($node)] = $links;
        // The scan of the document reads no text of a code span, which is plain text here.
        $this->run->autolinkCandidates = true;

        return $node;
    }

    private function reportRefused(InlineContent $node): void
    {
        if ($this->refused === []) {
            return;
        }
        $id = spl_object_id($node);
        foreach ($this->refused[$id] ?? [] as $link) {
            $this->leaves->linkDestination($link->href ?? '', $link);
        }
        unset($this->refused[$id]);
    }

    private function isResolved(Link $node): bool
    {
        return $node->key === null || $node->href !== null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param bool $inside
     *
     * @return array{0: string, 1: int}
     */
    private function written(array $list, bool $inside): array
    {
        $out = '';
        $lastBreak = -1;
        foreach ($list as $at => $node) {
            $break = $node instanceof SoftBreak || $node instanceof HardBreak;
            if ($break && $this->nodes->skippedBreak($list, $at, $inside)) {
                continue;
            }
            $this->reportRefused($node);
            $written = $this->verse && $node instanceof Text
                ? $this->verseText($node, !$inside && $out === '') : $this->inlineAt($list, $at);
            if ($node instanceof HardBreak) {
                $lastBreak = $written === "\\\n" ? strlen($out) : $lastBreak;
            } elseif ($out !== '' && ($out[-1] === '*' || $out[-1] === '~') && $this->nodes->delimiter($node) !== null) {
                $written = $this->seamSafe($node, $written, $out, $list, $at);
            }
            if (str_ends_with($out, '~~') && str_starts_with($written, '~~')) {
                $written = match (true) {
                    $node instanceof Delete => $this->element('del', $node->children, $node->attrs, ['critic-delete']),
                    $node instanceof Strike => $this->element('del', $node->children, $node->attrs),
                    default => $written,
                };
            }
            $safe = $this->flankingSafe($node, $written, MarkdownSyntax::charBefore($out, strlen($out)), $list, $at + 1);
            // A literal `!` right before a link would turn the pair into an image.
            if (str_starts_with($safe, '[') && str_ends_with($out, '!')) {
                $slashes = 0;
                while (($out[-2 - $slashes] ?? '') === '\\') {
                    $slashes++;
                }
                $out = $slashes % 2 === 0 ? substr($out, 0, -1) . '\\!' : $out;
            }
            $out .= $safe;
        }

        return [$out, $lastBreak];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param int $at
     */
    private function inlineAt(array $list, int $at): string
    {
        $node = $list[$at];
        if ($this->open === [] || (!$node instanceof Emphasis && !$node instanceof Strong)) {
            return $this->inline($node);
        }
        $previous = $this->starSeparated;
        $this->starSeparated = $this->separatedByText($list, $at, $node->children, $node instanceof Strong);
        try {
            return $this->inline($node);
        } finally {
            $this->starSeparated = $previous;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param int $at
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param bool $strong
     */
    private function separatedByText(array $list, int $at, array $children, bool $strong): bool
    {
        $first = $this->starSiblingText($children[0] ?? null);
        $last = $this->starSiblingText($children[count($children) - 1] ?? null);
        $before = $this->starSiblingText($list[$at - 1] ?? null);
        $after = $this->starSiblingText($list[$at + 1] ?? null);
        if ($first === null || $last === null) {
            return false;
        }
        $edge = $this->starChildren !== null && count($list) === count($this->starChildren)
            && $list[0] === $this->starChildren[0];
        $opensWithOuter = $edge && $at === 0;
        $closesWithOuter = $edge && $at === count($list) - 1;
        if ($opensWithOuter !== $closesWithOuter) {
            $text = $opensWithOuter ? $after : $before;

            return $text !== null && $this->touchingStarText($text, $first, $last, $opensWithOuter);
        }
        if ($opensWithOuter || $before === null || $after === null) {
            return false;
        }

        return $this->separatedStarText($before, $after, $first, $last, $strong);
    }

    private function starSiblingText(?InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof Text => $node->value,
            $node instanceof SmartPunctuation => $this->leaves->smartText($node),
            default => null,
        };
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     */
    public function verseLine(array $list): string
    {
        $this->verse = true;
        try {
            return $this->inlines($list);
        } finally {
            $this->verse = false;
        }
    }

    /**
     * Markdown::verseText(): a run of spaces and tabs keeps one U+00A0 per column where it leads the line or covers two
     * or more columns; each stretch between runs escapes on its own.
     */
    private function verseText(Text $node, bool $lead): string
    {
        $value = MarkdownSyntax::clean($node->value);
        $label = $this->run->linkDepth > 0;
        $autolinks = $this->autolinksOf($node);
        $paired = $this->pairsOf($node) ?? (str_contains($value, '_') ? MarkdownSyntax::pairedUnderscores($value) : []);
        $leads = $lead && strspn($value, " \t", 0, 1) === 1;
        if (!$leads && !str_contains($value, "\t") && !str_contains($value, '  ')) {
            return MarkdownSyntax::escapeText($value, $label, $paired, $autolinks);
        }
        $out = '';
        $column = 0;
        $from = 0;
        $length = strlen($value);
        $multibyte = preg_match('/[\x80-\xFF]/', $value) === 1;
        while ($from < $length) {
            $word = strcspn($value, " \t", $from);
            $part = substr($value, $from, $word);
            $out .= strpbrk($part, MarkdownSyntax::TEXT_SPECIAL) === false && $autolinks === null
                ? $part : MarkdownSyntax::escapeText($part, $label, $paired, $autolinks, $from);
            $column += $multibyte ? mb_strlen($part, 'UTF-8') : $word;
            $runStart = $from + $word;
            $run = strspn($value, " \t", $runStart);
            if ($run === 0) {
                break;
            }
            $start = $column;
            for ($i = $runStart; $i < $runStart + $run; $i++) {
                $column = $value[$i] === "\t" ? $column + 4 - $column % 4 : $column + 1;
            }
            $out .= ($leads && $runStart === 0) || $column - $start >= 2 ? str_repeat("\u{00A0}", $column - $start) : ' ';
            $from = $runStart + $run;
        }

        return $out;
    }

    /**
     * Markdown::enterAutolinkLine(): the outermost inline list outside link text decides the autolink escapes.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     */
    private function enterAutolinkLine(array $list): bool
    {
        if (!$this->run->autolinkCandidates || $this->autolinkLine || $this->run->linkDepth > 0) {
            return false;
        }
        $this->autolinkLine = true;
        $this->autolinks = $this->autolinkLines->escapes($list);

        return true;
    }

    /**
     * @return array<int, true>|null
     */
    private function autolinksOf(InlineContent $node): ?array
    {
        return $this->run->linkDepth > 0 ? null : $this->autolinks[spl_object_id($node)] ?? null;
    }

    /**
     * @return array<int, true>|null
     */
    private function pairsOf(InlineContent $node): ?array
    {
        return $this->underscorePairs[spl_object_id($node)] ?? null;
    }

    /**
     * Markdown::enterUnderscorePairs(): an inline extension makes the scan opaque, so the lists below it pair their own
     * underscores.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param bool $inside
     */
    private function enterUnderscorePairs(array $list, bool $inside): bool
    {
        if (count($list) < 2 && $inside) {
            return false;
        }
        $opaque = false;
        $count = $this->underscores->count($list, $opaque);
        if ($count > 1 && count($list) > 1) {
            $local = $this->underscores->pairs($list);
            if ($local !== null && $this->underscorePairs !== null) {
                foreach ($local as $id => $positions) {
                    $local[$id] = ($this->underscorePairs[$id] ?? []) + $positions;
                }
                $local += $this->underscorePairs;
            }
            $this->underscorePairs = $local ?? $this->underscorePairs;
        }
        if ($count > 0) {
            return false;
        }
        $this->underscoreFree = !$inside && !$opaque;

        return $this->underscoreFree;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param int $at
     */
    private function previousSibling(array $list, int $at): ?InlineContent
    {
        for ($before = $at - 1; $before >= 0; $before--) {
            $node = $list[$before];
            if (!$node instanceof Comment && !($node instanceof Text && $node->value === '')) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Markdown::seamSafe(): the right of two touching marks on one delimiter character takes its HTML element, unless
     * an emphasis and a strong can share the joined run.
     *
     * @param \MarkupCarve\Carve\Ast\InlineContent $node
     * @param string $written
     * @param string $out
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param int $at
     */
    private function seamSafe(InlineContent $node, string $written, string $out, array $list, int $at): string
    {
        $previous = $this->previousSibling($list, $at);
        if ($previous === null || !$this->nodes->sharesRun($node, $previous)) {
            return $written;
        }
        $delimiter = (string)$this->nodes->delimiter($node);
        $closing = (string)$this->nodes->delimiter($previous);
        if (!str_starts_with($written, $delimiter) || !str_ends_with($out, $closing)) {
            return $written;
        }
        preg_match('/\p{White_Space}*$/uD', $written, $tm);
        $trail = $tm[0] ?? '';
        $core = substr($written, 0, strlen($written) - strlen($trail));
        $n = strlen($delimiter);
        if (!str_ends_with($core, $delimiter) || strlen($core) <= $n * 2) {
            return $written;
        }
        if ($closing[0] === '*' && substr($out, -strlen($closing) - 1, 1) === '*') {
            return $this->nodes->htmlFallback($node, substr($core, $n, -$n)) . $trail;
        }
        $joinedBefore = MarkdownSyntax::charBefore($out, strlen($out) - strlen($closing));
        $joinedAfter = MarkdownSyntax::charAt($core, $n);
        if (
            $closing !== $delimiter && MarkdownSyntax::flanks($joinedBefore, $joinedAfter, true)
            && MarkdownSyntax::flanks($joinedBefore, $joinedAfter, false)
        ) {
            return $written;
        }

        return $this->nodes->htmlFallback($node, substr($core, $n, -$n)) . $trail;
    }

    /**
     * Markdown::firstCharacter(): the first character the inlines from `$from` on would write.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param int $from
     * @param \MarkupCarve\Carve\Ast\InlineContent $previous
     */
    private function firstCharacter(array $list, int $from, InlineContent $previous): string
    {
        $count = count($list);
        for ($at = $from; $at < $count; $at++) {
            $node = $list[$at];
            if ($node instanceof Comment || ($node instanceof Text && $node->value === '')) {
                continue;
            }
            if ($this->nodes->delimiter($node) !== null && $this->nodes->sharesRun($node, $previous)) {
                return '<';
            }

            return match (true) {
                $node instanceof Text => MarkdownSyntax::charAt($node->value, 0),
                $node instanceof SoftBreak, $node instanceof HardBreak => "\n",
                $node instanceof Code => '`',
                $node instanceof SmartPunctuation => MarkdownSyntax::charAt($this->leaves->smartText($node), 0),
                $node instanceof Link, $node instanceof Image, $node instanceof Autolink => '[',
                default => 'a',
            };
        }

        return '';
    }

    /**
     * Markdown::flankingSafe(): a delimiter run that would not flank is written as the HTML element.
     *
     * @param \MarkupCarve\Carve\Ast\InlineContent $node
     * @param string $written
     * @param string $before
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param int $next
     */
    private function flankingSafe(InlineContent $node, string $written, string $before, array $list, int $next): string
    {
        $delimiter = $this->nodes->delimiter($node);
        if ($delimiter === null) {
            return $written;
        }
        $lead = $trail = '';
        $n = strlen($delimiter);
        if (str_starts_with($written, $delimiter) && str_ends_with($written, $delimiter)) {
            if (strlen($written) <= $n * 2) {
                return $written;
            }
            $core = substr($written, $n, -$n);
        } else {
            $core = MarkdownSyntax::movedSpaceRun($delimiter, $written, $lead, $trail);
            if ($core === null) {
                return $written;
            }
            $before = $lead === '' ? $before : MarkdownSyntax::charBefore($lead, strlen($lead));
        }
        $after = $trail === '' ? $this->firstCharacter($list, $next, $node) : MarkdownSyntax::charAt($trail, 0);
        $nestedStrong = $node instanceof Emphasis && str_starts_with($core, '**') && str_ends_with($core, '**');
        $openingInside = MarkdownSyntax::charAt($core, $nestedStrong ? 2 : 0);
        $closingInside = MarkdownSyntax::charBefore($core, strlen($core) - ($nestedStrong ? 2 : 0));
        if (MarkdownSyntax::flanks($before, $openingInside, true) && MarkdownSyntax::flanks($closingInside, $after, false)) {
            return $written;
        }

        return $lead . $this->nodes->htmlFallback($node, $core) . $trail;
    }

    private function inline(InlineContent $node): string
    {
        if ($this->profile !== null && $node instanceof Node && !$this->profile->allowsInline($node)) {
            $this->profile->degraded($node);

            return MarkdownSyntax::escapeText($this->profile->inlineText($node), $this->run->linkDepth > 0);
        }

        return match (true) {
            $node instanceof Text
                => MarkdownSyntax::escapeText($node->value, $this->run->linkDepth > 0, $this->pairsOf($node), $this->autolinksOf($node)),
            $node instanceof Emphasis => $this->delimitedNode($node, $node->children, $node->attrs, '*', 'em'),
            $node instanceof Strong => $this->delimitedNode($node, $node->children, $node->attrs, '**', 'strong'),
            $node instanceof SoftBreak => $this->singleLine > 0 ? ' ' : "\n",
            $node instanceof HardBreak => $this->singleLine > 0 ? '<br>' : "\\\n",
            $node instanceof Code => MarkdownSyntax::codeSpan($node->value),
            $node instanceof Link => $this->link($node),
            $node instanceof SmartPunctuation => MarkdownSyntax::escapeText($this->leaves->smartText($node)),
            $node instanceof Comment => '',
            default => $this->marked($node),
        };
    }

    private function marked(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Strike => $this->delimitedNode($node, $node->children, $node->attrs, '~~', 'del'),
            $node instanceof Delete => (string)preg_replace(
                '/^(\p{White_Space}*)<del>/u',
                '$1<del class="critic-delete">',
                $this->delimitedNode($node, $node->children, $node->attrs, '~~', 'del', ['critic-delete']),
                1,
            ),
            $node instanceof Underline => $this->element('u', $node->children, $node->attrs),
            $node instanceof Subscript => $this->element('sub', $node->children, $node->attrs),
            $node instanceof Superscript => $this->element('sup', $node->children, $node->attrs),
            $node instanceof Highlight => $this->element('mark', $node->children, $node->attrs),
            $node instanceof Insert => $this->element('ins', $node->children, $node->attrs),
            $node instanceof SmallCaps => $this->element('span', $node->children, $node->attrs, ['smallcaps']),
            $node instanceof Span => $this->span($node),
            default => $this->literal($node),
        };
    }

    private function literal(InlineContent $node): string
    {
        return match (true) {
            $node instanceof LiteralInline => $this->escapedLiteral($node, $node->value),
            $node instanceof Symbol => $this->escapedLiteral($node, ':' . $node->name . ':'),
            $node instanceof Mention => $this->social($node, true, $node->target, $node->label ?? '@' . $node->target),
            $node instanceof Tag => $this->social($node, false, $node->name, '#' . $node->name),
            $node instanceof CitationGroup => $this->escapedLiteral($node, $node->raw),
            $node instanceof NonBreakingSpace => "\u{00A0}",
            $node instanceof CaptionNumber => (string)($node->n ?? $this->run->rowCaptionNumbers[spl_object_id($node)] ?? '#'),
            $node instanceof CriticComment => '<span class="critic-comment">' . MarkdownSyntax::escapeText($node->value) . '</span>',
            $node instanceof Math => $this->leaves->math($node),
            default => $this->leaf($node),
        };
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function leaf(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Image => $this->leaves->image($node),
            $node instanceof Autolink => $this->leaves->autolink($node),
            $node instanceof Xref => $this->leaves->xref($node),
            $node instanceof FootnoteRef => $this->leaves->footnoteRef($node),
            $node instanceof InlineFootnote => $this->inlineFootnote($node),
            $node instanceof Abbreviation => $this->leaves->abbreviation($node, $this->abbrDepth > 0),
            $node instanceof RawInline => $this->rawInline($node),
            $node instanceof InlineExtension
                => $this->exporters->output($node, fn (): string => $this->inlines($this->nodes->extensionContent($node))),
            $node instanceof Ruby => $this->ruby($node),
            default => throw new UnsupportedNode(),
        };
    }

    /**
     * Markdown::ruby(): a supplied tree's ruby as the HTML element, each base with its annotation.
     */
    private function ruby(Ruby $node): string
    {
        $out = '<ruby' . MarkdownSyntax::htmlAttributes($this->nodes->attrs($node->attrs)) . '>';
        foreach ($node->pairs as $pair) {
            $out .= $this->inlines($pair->base) . '<rp>(</rp><rt>' . $this->inlines($pair->annotation) . '</rt><rp>)</rp>';
        }

        return $out . '</ruby>';
    }

    /**
     * Markdown::rawInline(): raw HTML escaped, any other format dropped.
     */
    private function rawInline(RawInline $node): string
    {
        if ($node->format !== 'html') {
            $message = 'Dropped inline raw format "' . $node->format . '" while rendering markdown';
            $this->run->losses->record($node, 'raw-format-dropped', $message);

            return '';
        }
        $this->run->losses->record($node, 'raw-html-escaped', 'Escaped raw HTML in Markdown');

        return MarkdownSyntax::escapeRawHtml($node->value);
    }

    /**
     * Markdown::social(): C2-H-126, a mention or a tag is a link where `social` gives a URL for it.
     */
    private function social(Mention|Tag $node, bool $mention, string $name, string $label): string
    {
        $url = $this->run->linkDepth > 0 ? null : $this->leaves->socialUrl($mention, $name);
        if ($url === null) {
            return $this->escapedLiteral($node, $label);
        }

        $text = $this->leaves->linkText(MarkdownSyntax::escapeText($label, true));

        return '[' . $text . '](' . $this->leaves->linkDestination($url, $node) . ')';
    }

    private function escapedLiteral(InlineContent $node, string $text): string
    {
        return MarkdownSyntax::escapeText($text, paired: $this->pairsOf($node), autolinks: $this->autolinksOf($node));
    }

    /**
     * @param string $tag
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<string> $base
     */
    private function element(string $tag, array $children, ?Attributes $attrs, array $base = []): string
    {
        return '<' . $tag . MarkdownSyntax::htmlAttributes($this->nodes->attrs($attrs), $base) . '>' . $this->inlines($children)
            . '</' . $tag . '>';
    }

    /**
     * Markdown::delimitedNode(): a run inside a run of the same delimiter, or with attributes, takes the HTML element.
     *
     * @param \MarkupCarve\Carve\Ast\InlineContent $node
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param string $delimiter
     * @param string $tag
     * @param array<string> $base
     */
    private function delimitedNode(
        InlineContent $node,
        array $children,
        ?Attributes $attrs,
        string $delimiter,
        string $tag,
        array $base = [],
    ): string {
        if (MarkdownSyntax::hasAttributes($this->nodes->attrs($attrs)) || $this->clashes($delimiter)) {
            return $node instanceof Delete
                ? $this->element($tag, $children, $attrs, $base) : $this->htmlMark($tag, $children, $attrs, $base);
        }
        $this->open[] = $delimiter;
        $previousCombinedStrong = $this->combinedStrong;
        $previousChildren = $this->starChildren;
        $this->starChildren = $delimiter === '*' || $delimiter === '**' ? $children : null;
        $this->combinedStrong = $delimiter === '*' && count($children) === 1 && $children[0] instanceof Strong;
        try {
            return MarkdownSyntax::delimited($this->inlines($children), $delimiter, $tag);
        } finally {
            $this->combinedStrong = $previousCombinedStrong;
            $this->starChildren = $previousChildren;
            array_pop($this->open);
        }
    }

    private function clashes(string $delimiter): bool
    {
        if ($this->open === []) {
            return false;
        }
        if ($delimiter !== '*' && $delimiter !== '**') {
            return in_array($delimiter, $this->open, true);
        }

        return (in_array('*', $this->open, true) && !($delimiter === '**' && ($this->combinedStrong || $this->starSeparated)))
            || (in_array('**', $this->open, true) && !($delimiter === '*' && ($this->htmlBoundary || $this->starSeparated)));
    }

    /**
     * @param string $tag
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<string> $base
     */
    private function htmlMark(string $tag, array $children, ?Attributes $attrs, array $base): string
    {
        $boundary = $this->htmlBoundary;
        $this->htmlBoundary = true;
        try {
            return $this->element($tag, $children, $attrs, $base);
        } finally {
            $this->htmlBoundary = $boundary;
        }
    }

    private function link(Link $node): string
    {
        if ($node->key !== null && $node->href === null) {
            $label = $this->leaves->referenceLabel($node->refForm, $node->key, $node->attrs, $node->lang);

            return '[' . $this->inlines($node->children) . '\]' . MarkdownSyntax::escapeText($label);
        }
        if ($this->run->linkDepth > 0) {
            return $this->inlines($node->children);
        }
        $destination = $this->leaves->linkDestination($node->href ?? '', $node);
        $this->run->linkDepth++;
        try {
            $text = $this->leaves->linkText($this->inlines($node->children));
        } finally {
            $this->run->linkDepth--;
        }
        $title = $this->leaves->linkTitle($node->tooltip, $node->attrs, $node->key);

        return '[' . $text . '](' . $this->leaves->target($destination, $title) . ')';
    }

    private function span(Span $node): string
    {
        $abbr = $this->nodes->attrs($node->attrs)?->exact('abbr');
        if ($abbr === null) {
            return $this->inlines($node->children);
        }
        $this->abbrDepth++;
        try {
            $inner = $this->inlines($node->children);
        } finally {
            $this->abbrDepth--;
        }
        if ($abbr === '' || !$this->run->derive($node, $abbr)) {
            return $inner;
        }

        return '<abbr title="' . MarkdownSyntax::escapeAttribute($abbr) . '">' . $inner . '</abbr>';
    }

    private function inlineFootnote(InlineFootnote $node): string
    {
        $id = spl_object_id($node);
        $known = $this->run->inlineNotes[$id]['key'] ?? null;
        if ($known !== null) {
            return '[^' . $known . ']';
        }
        $key = $this->run->nextInlineNoteKey();
        $depth = $this->run->linkDepth;
        $this->run->linkDepth = 0;
        try {
            $body = $this->inlines($node->children);
        } finally {
            $this->run->linkDepth = $depth;
        }
        $definition = MarkdownSyntax::withMarker('[^' . $key . ']: ', MarkdownSyntax::paragraphText($body) . "\n\n", 4);
        $this->run->inlineNotes[$id] = ['key' => $key, 'definition' => $definition];

        return '[^' . $key . ']';
    }
}

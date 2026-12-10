<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use Closure;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Resolve\PlainText;
use Normalizer;
use Throwable;

/**
 * The Markdown export (carve-js `src/export/markdown.ts`): CommonMark with the GFM tables, task lists, strikethrough
 * and footnotes. What Markdown cannot spell falls back to inline HTML (escaped where it is author content) or
 * flattens, and the flattening is reported.
 *
 * @internal
 */
final class Markdown
{
    use SeparatedStarText;

    /**
     * The method that writes each node type.
     *
     * @var array<string, string>
     */
    private const BLOCK_METHODS = [
        'heading' => 'heading',
        'paragraph' => 'blockParagraph',
        'leaf_extension' => 'leafExtension',
        'code_block' => 'blockCodeBlock',
        'block_quote' => 'blockBlockQuote',
        'list' => 'blockList',
        'thematic_break' => 'blockThematicBreak',
        'table' => 'blockTable',
        'line_block' => 'lineBlock',
        'figure_group' => 'blockFigureGroup',
        'raw_block' => 'rawBlock',
        'abbreviation_def' => 'blockAbbreviationDef',
        'link_reference_definition' => 'linkDefinition',
    ];

    /**
     * The containers Markdown has no form for: their title lines and blocks join the blocks around them.
     *
     * @var array<string, string>
     */
    private const FLATTENED = [
        'section' => 'flatSection',
        'admonition' => 'flatTitled',
        'directive' => 'flatTitled',
        'div' => 'flatDiv',
        'definition_list' => 'flatDefinitionList',
        'include' => 'flatInclude',
        'block_extension' => 'flatBlockExtension',
    ];

    /**
     * The method that writes each node type.
     *
     * @var array<string, string>
     */
    private const INLINE_METHODS = [
        'text' => 'inlineText',
        'emphasis' => 'inlineEmphasis',
        'strong' => 'inlineStrong',
        'strike' => 'inlineStrike',
        'delete' => 'inlineDelete',
        'span' => 'span',
        'code' => 'inlineCode',
        'literal_inline' => 'inlineLiteralInline',
        'math' => 'math',
        'link' => 'link',
        'image' => 'image',
        'autolink' => 'autolink',
        'xref' => 'xref',
        'footnote_ref' => 'footnoteRef',
        'inline_footnote' => 'inlineInlineFootnote',
        'abbreviation' => 'abbreviation',
        'ruby' => 'ruby',
        'raw_inline' => 'rawInline',
        'symbol' => 'inlineSymbol',
        'mention' => 'inlineMention',
        'tag' => 'inlineTag',
        'inline_extension' => 'inlineInlineExtension',
        'critic_comment' => 'inlineCriticComment',
        'caption_number' => 'inlineCaptionNumber',
        'citation_group' => 'inlineCitationGroup',
        'smart_punctuation' => 'inlineSmartPunctuation',
        'non_breaking_space' => 'inlineNonBreakingSpace',
        'soft_break' => 'inlineSoftBreak',
        'hard_break' => 'inlineHardBreak',
    ];

    /**
     * @var array<string, true>
     */
    private const ATTRIBUTE_BLOCKS = [
        'heading' => true,
        'paragraph' => true,
        'code_block' => true,
        'block_quote' => true,
        'list' => true,
        'table' => true,
        'thematic_break' => true,
        'admonition' => true,
        'directive' => true,
        'line_block' => true,
        'definition_list' => true,
        'figure_group' => true,
    ];

    /**
     * The text GFM slugs: `<br>` adds none, a no-break space and an emoji shortcode are dropped, as 0.1 slugged them.
     *
     * @var array<string, string>
     */
    private const GFM_HEADING_TEXT = [
        'hard_break' => '',
        'non_breaking_space' => "\u{00a0}",
        'symbol' => '',
    ];

    /**
     * @var array<string, true>
     */
    private const SLUG_CONTAINERS = [
        'section' => true,
        'include' => true,
        'block_quote' => true,
        'div' => true,
        'admonition' => true,
        'directive' => true,
        'list' => true,
        'list_item' => true,
        'footnote' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const TABLE_MAY_FOLLOW = ['paragraph' => true, 'heading' => true, 'code_block' => true, 'thematic_break' => true];

    /**
     * @var array<string, array{0: string, 1: array<string>}>
     */
    private const ELEMENTS = [
        'underline' => ['u', []],
        'subscript' => ['sub', []],
        'superscript' => ['sup', []],
        'highlight' => ['mark', []],
        'insert' => ['ins', []],
        'small_caps' => ['span', ['smallcaps']],
    ];

    /**
     * The delimiter run of each mark the export can write with one.
     *
     * @var array<string, string>
     */
    private const MARK_DELIMITERS = ['emphasis' => '*', 'strong' => '**', 'strike' => '~~', 'delete' => '~~'];

    /**
     * The field holding the literal text of the inlines the underscore scan reads directly.
     *
     * @var array<string, string>
     */
    private const SCANNED_FIELDS = [
        'text' => 'value',
        'literal_inline' => 'value',
        'tag' => 'name',
        'symbol' => 'name',
        'citation_group' => 'raw',
    ];

    /**
     * @var array<string, string>
     */
    private const ALIGN_ROW = ['left' => ':---', 'center' => ':---:', 'right' => '---:'];

    /**
     * Heading slugs by the id the document gave each heading: GFM has no id syntax, so a link uses the GFM slug.
     *
     * @var array<string, string>
     */
    private array $slugs = [];

    /**
     * @var array<string, true>
     */
    private array $footnotes = [];

    /**
     * @var array<int|string, true>
     */
    private array $reservedFootnoteKeys = [];

    /**
     * @var array<int, array{key: string, definition: string}>
     */
    private array $inlineNotes = [];

    private int $nextInlineNote = 1;

    /**
     * @var array<string, true>
     */
    private array $referenced = [];

    private int $abbrDepth = 0;

    /**
     * Above 0 while the children of an inline node are written.
     */
    private int $inlineLevel = 0;

    /**
     * Literal underscores that could pair across flattened inline nodes: byte positions by node object id.
     *
     * @var array<int, array<int, true>>|null
     */
    private ?array $underscorePairs = null;

    /**
     * The outermost inline list being written holds no literal underscore that any list below it could pair.
     */
    private bool $underscoreFree = false;

    /**
     * The delimiter runs open around the inline being written.
     *
     * @var array<string>
     */
    private array $open = [];

    /**
     * Inside a table cell or a heading, which hold one line: a hard break is `<br>` and a soft break a space.
     */
    private int $singleLine = 0;

    /**
     * An inline HTML mark separates the current run from its enclosing run.
     */
    private bool $htmlBoundary = false;

    private bool $starSeparated = false;

    /**
     * The current emphasis contains exactly one strong child, so their stars may form one run.
     */
    private bool $combinedStrong = false;

    /**
     * Inside a line of a line block, whose spaces keep their columns (C2-H-043).
     */
    private bool $verse = false;

    /**
     * A block quote keeps its authored empty lines after raw HTML, as the 0.1 exporter did.
     */
    private int $quoteDepth = 0;

    /**
     * The opt-in 0.1 Markdown carrier mode.
     */
    private bool $roundtrip = false;

    /**
     * Number of carried colon fences around the current block.
     */
    private int $carrierDepth = 0;

    /**
     * Admonition carrier pairs the current GFM importer can restore around this block.
     */
    private int $admonitionDepth = 0;

    private ?Profile $profile;

    /**
     * Whether any text of the document could open a GFM autolink, so a document without one skips the line views.
     */
    private bool $autolinkCandidates = false;

    /**
     * Literal `:`, `.` and `@` that would open a GFM autolink, decided once per outermost inline list.
     *
     * @var array<int, array<int, true>>|null
     */
    private ?array $autolinks = null;

    private bool $autolinkLine = false;

    private function __construct(private Exporter $x)
    {
        $this->profile = $x->profile === RenderProfile::Full ? null : new Profile($x->profile, new RenderLog());
        $this->profile?->measure($x->document);
        if ($this->profile !== null) {
            $this->profile->renderState = $x->renderState();
        }
    }

    public static function export(Exporter $x, bool $roundtrip = false): string
    {
        $m = new self($x);
        $m->roundtrip = $roundtrip;
        $m->collectKeys();
        $m->headingSlugs();
        $written = $m->blocks($x->document->children ?? []) . $m->footnoteSection();
        $body = rtrim((string)preg_replace('/^\n+/', '', $written));
        $head = $m->frontmatter();
        if ($body === '') {
            return $head === '' ? '' : rtrim($head) . "\n";
        }

        return ExportText::stripBidi($head . $body . "\n");
    }

    /**
     * C2-H-043: the text of a line-block line, with U+00A0 where the HTML render writes `&nbsp;`. A run of spaces and
     * tabs keeps one U+00A0 per column when it leads the line or covers two or more columns; a tab advances to the next
     * multiple of 4. Every escape treats a space beside a character like the edge of the text, so each stretch between
     * runs escapes on its own.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param bool $lead No earlier inline has written content on this line.
     *
     * @return string
     */
    private function verseText(Node $node, bool $lead): string
    {
        $value = MarkdownSyntax::clean(Exporter::str($node->f['value'] ?? ''));
        $label = $this->x->linkDepth > 0;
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
     * @param array<\MarkupCarve\Carve\Node> $list
     *
     * @return string
     */
    private function verseLine(array $list): string
    {
        $this->verse = true;
        try {
            return $this->inlines($list);
        } finally {
            $this->verse = false;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $list
     *
     * @return string
     */
    private function inlines(array $list): string
    {
        return $this->x->nested(function () use ($list): string {
            $inside = $this->inlineLevel > 0;
            $previousPairs = $this->underscorePairs;
            $freeRoot = !$this->underscoreFree && $this->enterUnderscorePairs($list, $inside);
            $autolinkRoot = $this->enterAutolinkLine($list);
            $out = '';
            $lastBreak = -1;
            $this->inlineLevel++;
            try {
                foreach ($list as $at => $node) {
                    if (($node->type === 'soft_break' || $node->type === 'hard_break') && Exporter::isSkippedBreak($list, $at, $inside)) {
                        continue;
                    }
                    $type = $node->type;
                    if ($type === 'text') {
                        $written = $this->verse ? $this->verseText($node, !$inside && $out === '') : $this->inline($node);
                    } else {
                        $written = $this->inlineAt($list, $at);
                        if ($type === 'hard_break') {
                            $lastBreak = $written === "\\\n" ? strlen($out) : $lastBreak;
                        } elseif ($out !== '' && ($out[-1] === '*' || $out[-1] === '~') && isset(self::MARK_DELIMITERS[$type])) {
                            $written = $this->seamSafe($node, $written, $out, $list, $at);
                        }
                    }
                    if (str_ends_with($out, '~~') && str_starts_with($written, '~~')) {
                        $written = match ($node->type) {
                            'delete' => $this->element('del', $node, ['critic-delete']),
                            'strike' => $this->element('del', $node),
                            default => $written,
                        };
                    }
                    $out .= $this->flankingSafe($node, $written, MarkdownSyntax::charBefore($out, strlen($out)), $list, $at + 1);
                }
            } finally {
                $this->inlineLevel--;
                $this->underscorePairs = $previousPairs;
                if ($freeRoot) {
                    $this->underscoreFree = false;
                }
                if ($autolinkRoot) {
                    $this->autolinkLine = false;
                    $this->autolinks = null;
                }
            }

            return $lastBreak < 0 ? $out : MarkdownSyntax::terminalBreak($out, $lastBreak);
        });
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param int $at
     */
    private function inlineAt(array $list, int $at): string
    {
        $node = $list[$at];
        if ($this->open === [] || ($node->type !== NodeType::Emphasis->value && $node->type !== NodeType::Strong->value)) {
            return $this->inline($node);
        }
        $previous = $this->starSeparated;
        $this->starSeparated = $this->separatedByText($list, $at, $node);
        try {
            return $this->inline($node);
        } finally {
            $this->starSeparated = $previous;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param \MarkupCarve\Carve\Node $node
     * @param int $at
     */
    private function separatedByText(array $list, int $at, Node $node): bool
    {
        $before = $list[$at - 1] ?? null;
        $after = $list[$at + 1] ?? null;
        $children = $node->children ?? [];
        $first = $children[0] ?? null;
        $last = $children[count($children) - 1] ?? null;
        if (
            $before?->type !== NodeType::Text->value || $after?->type !== NodeType::Text->value
            || $first?->type !== NodeType::Text->value || $last?->type !== NodeType::Text->value
        ) {
            return false;
        }

        return $this->separatedStarText(
            Exporter::str($before->f['value'] ?? ''),
            Exporter::str($after->f['value'] ?? ''),
            Exporter::str($first->f['value'] ?? ''),
            Exporter::str($last->f['value'] ?? ''),
        );
    }

    /**
     * The outermost inline list outside link text decides the autolink escapes for every list it writes.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     *
     * @return bool
     */
    private function enterAutolinkLine(array $list): bool
    {
        if (!$this->autolinkCandidates || $this->autolinkLine || $this->x->linkDepth > 0) {
            return false;
        }
        $this->autolinkLine = true;
        $this->autolinks = MarkdownAutolinks::escapes($list, self::inlineLiteral(...), self::flattenedInlines(...));

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array<int, true>|null
     */
    private function autolinksOf(Node $node): ?array
    {
        return $this->x->linkDepth > 0 ? null : $this->autolinks[spl_object_id($node)] ?? null;
    }

    /**
     * The literal text a node writes with nothing of its own around it, before escaping.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string|null
     */
    private static function inlineLiteral(Node $node): ?string
    {
        $f = $node->f;

        return match ($node->type) {
            'text', 'literal_inline' => MarkdownSyntax::clean(Exporter::str($f['value'] ?? '')),
            'mention' => MarkdownSyntax::clean(Exporter::mentionText($node)),
            'tag' => MarkdownSyntax::clean('#' . Exporter::str($f['name'] ?? '')),
            'citation_group' => MarkdownSyntax::clean(Exporter::str($f['raw'] ?? '')),
            'symbol' => ':' . MarkdownSyntax::clean(Exporter::str($f['name'] ?? '')) . ':',
            default => null,
        };
    }

    /**
     * The inlines a span or an inline extension writes with no markup around them.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array<\MarkupCarve\Carve\Node>|null
     */
    private static function flattenedInlines(Node $node): ?array
    {
        return match ($node->type) {
            'span' => $node->children ?? [],
            'inline_extension' => Exporter::extensionContent($node, false),
            default => null,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array<int, true>|null
     */
    private function pairsOf(Node $node): ?array
    {
        return $this->underscorePairs[spl_object_id($node)] ?? null;
    }

    /**
     * Pairs the literal underscores of `$list` across its nodes. Returns true when it marked an outermost list free of
     * underscores, which spares every list below it the pairing.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param bool $inside
     *
     * @return bool
     */
    private function enterUnderscorePairs(array $list, bool $inside): bool
    {
        if (count($list) < 2 && $inside) {
            return false;
        }
        $opaque = false;
        $count = self::underscoreScan($list, $opaque);
        if ($count > 1 && count($list) > 1) {
            $this->underscorePairs = self::mergedUnderscorePairs($this->underscorePairs, self::inlineUnderscorePairs($list));
        }
        if ($count > 0) {
            return false;
        }
        $this->underscoreFree = !$inside && !$opaque;

        return $this->underscoreFree;
    }

    /**
     * The underscores of the literals and raw HTML of `$children`, counted up to 2: one alone cannot pair. A ruby or an
     * inline extension may write inline lists the scan does not reach, so it makes the result `$opaque`.
     *
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param bool $opaque
     * @param int $count
     *
     * @return int
     */
    private static function underscoreScan(array $children, bool &$opaque, int $count = 0): int
    {
        foreach ($children as $node) {
            if ($node->type === 'ruby' || $node->type === 'inline_extension') {
                $opaque = true;
            }
            $field = self::SCANNED_FIELDS[$node->type] ?? null;
            if ($field !== null) {
                $value = $node->f[$field] ?? '';
                $count += is_string($value) ? substr_count($value, '_') : 0;
            } elseif ($node->type === 'mention' || $node->type === 'raw_inline') {
                $count += substr_count(self::scannedText($node), '_');
            } elseif ($node->children !== null) {
                $count = self::underscoreScan($node->children, $opaque, $count);
            }
            if ($count > 1) {
                return $count;
            }
        }

        return $count;
    }

    /**
     * The text the scan counts for a mention, or for raw HTML, which Markdown writes without escapes.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private static function scannedText(Node $node): string
    {
        if ($node->type === 'mention') {
            return Exporter::mentionText($node);
        }

        return ($node->f['format'] ?? null) === 'html' ? Exporter::str($node->f['value'] ?? '') : '';
    }

    /**
     * A view of literal text across flattened nodes, with each underscore mapped back to its node.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     *
     * @return array<int, array<int, true>>|null
     */
    private static function inlineUnderscorePairs(array $list): ?array
    {
        $marks = [];
        $view = '';
        self::underscoreView($list, $marks, $view);
        if ($marks === []) {
            return null;
        }
        $paired = MarkdownSyntax::pairedUnderscores($view);
        if ($paired === []) {
            return null;
        }
        $byNode = [];
        foreach ($marks as [$id, $local, $global]) {
            if (isset($paired[$global])) {
                $byNode[$id][$local] = true;
            }
        }

        return $byNode;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param array<array{int, int, int}> $marks
     * @param string $view
     *
     * @return void
     */
    private static function underscoreView(array $children, array &$marks, string &$view): void
    {
        foreach ($children as $node) {
            $value = self::inlineLiteral($node);
            if ($value !== null) {
                $id = spl_object_id($node);
                for ($at = strpos($value, '_'); $at !== false; $at = strpos($value, '_', $at + 1)) {
                    $marks[] = [$id, $at, strlen($view) + $at];
                }
                $view .= $value;
            } elseif ($node->type === 'soft_break' || $node->type === 'hard_break') {
                $view .= "\n";
            } elseif ($node->type === 'comment') {
                continue;
            } elseif ($node->type === 'raw_inline' && ($node->f['format'] ?? null) === 'html') {
                $view .= MarkdownSyntax::underscorePairingView(MarkdownSyntax::escapeRawHtml(Exporter::str($node->f['value'] ?? '')));
            } elseif ($node->children !== null) {
                $flattened = self::flattenedInlines($node) !== null;
                if (!$flattened) {
                    $view .= '~';
                }
                self::underscoreView($node->children, $marks, $view);
                if (!$flattened) {
                    $view .= '~';
                }
            } else {
                // A generated inline may end in punctuation; its unknown edge counts as punctuation so marks cannot pair.
                $view .= '~';
            }
        }
    }

    /**
     * @param array<int, array<int, true>>|null $parent
     * @param array<int, array<int, true>>|null $local
     *
     * @return array<int, array<int, true>>|null
     */
    private static function mergedUnderscorePairs(?array $parent, ?array $local): ?array
    {
        if ($local === null || $parent === null) {
            return $local ?? $parent;
        }
        foreach ($local as $id => $positions) {
            $parent[$id] = ($parent[$id] ?? []) + $positions;
        }

        return $parent;
    }

    /**
     * The sibling before `$at`, past comments and empty text, which write nothing.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param int $at
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private static function previousSibling(array $list, int $at): ?Node
    {
        for ($before = $at - 1; $before >= 0; $before--) {
            $node = $list[$before];
            if ($node->type !== 'comment' && !($node->type === 'text' && Exporter::str($node->f['value'] ?? '') === '')) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Whether `$node` and `$previous` are marks whose delimiters are made of one character.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Node|null $previous
     *
     * @return bool
     */
    private static function sharesRun(Node $node, ?Node $previous): bool
    {
        $mine = self::MARK_DELIMITERS[$node->type] ?? null;
        $theirs = $previous === null ? null : self::MARK_DELIMITERS[$previous->type] ?? null;

        return $mine !== null && $theirs !== null && $mine[0] === $theirs[0];
    }

    /**
     * carve#2045: touching delimiter runs of one character read as one run. The right of two adjacent marks takes its
     * HTML element, unless they are an emphasis and a strong whose joined run can both close the left and open the right.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $written
     * @param string $out
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param int $at
     *
     * @return string
     */
    private function seamSafe(Node $node, string $written, string $out, array $list, int $at): string
    {
        $previous = self::previousSibling($list, $at);
        if ($previous === null || !self::sharesRun($node, $previous)) {
            return $written;
        }
        $delimiter = self::MARK_DELIMITERS[$node->type];
        $closing = self::MARK_DELIMITERS[$previous->type];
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
        // The left mark may itself end in a combined emphasis/strong run. Another star run can re-pair all of it.
        if ($closing[0] === '*' && substr($out, -strlen($closing) - 1, 1) === '*') {
            return self::flankingFallback($node, substr($core, $n, -$n)) . $trail;
        }
        $joinedBefore = MarkdownSyntax::charBefore($out, strlen($out) - strlen($closing));
        $joinedAfter = MarkdownSyntax::charAt($core, $n);
        if (
            $closing !== $delimiter && MarkdownSyntax::flanks($joinedBefore, $joinedAfter, true)
            && MarkdownSyntax::flanks($joinedBefore, $joinedAfter, false)
        ) {
            return $written;
        }

        return self::flankingFallback($node, substr($core, $n, -$n)) . $trail;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param string $core
     *
     * @return string
     */
    private static function flankingFallback(Node $node, string $core): string
    {
        if ($node->type === 'delete') {
            return '<del class="critic-delete">' . $core . '</del>';
        }
        $tag = $node->type === 'emphasis' ? 'em' : ($node->type === 'strong' ? 'strong' : 'del');

        return '<' . $tag . '>' . $core . '</' . $tag . '>';
    }

    /**
     * The first character the inlines from `$from` on would write, without reporting anything twice.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param int $from
     * @param \MarkupCarve\Carve\Node $previous
     *
     * @return string
     */
    private function firstCharacter(array $list, int $from, Node $previous): string
    {
        $count = count($list);
        for ($at = $from; $at < $count; $at++) {
            $node = $list[$at];
            if ($node->type === 'comment' || ($node->type === 'text' && Exporter::str($node->f['value'] ?? '') === '')) {
                continue;
            }
            // The right of two adjacent marks on one delimiter character takes its HTML element where the run fails (`seamSafe`).
            if (isset(self::MARK_DELIMITERS[$node->type]) && self::sharesRun($node, $previous)) {
                return '<';
            }

            return match ($node->type) {
                'text' => MarkdownSyntax::charAt(Exporter::str($node->f['value'] ?? ''), 0),
                'soft_break', 'hard_break' => "\n",
                'code' => '`',
                'smart_punctuation' => MarkdownSyntax::charAt($this->x->smartText($node), 0),
                'link', 'image', 'autolink' => '[',
                // Every other inline starts with markup or a letter of its own; a letter stands for both.
                default => 'a',
            };
        }

        return '';
    }

    /**
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @return T
     */
    private function oneLine(Closure $run): mixed
    {
        $this->singleLine++;
        try {
            return $run();
        } finally {
            $this->singleLine--;
        }
    }

    /**
     * @param string $tag
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string> $base
     *
     * @return string
     */
    private function element(string $tag, Node $node, array $base = []): string
    {
        return '<' . $tag . MarkdownSyntax::htmlAttributes($node->attrs(), $base) . '>' . $this->inlines($node->children ?? [])
            . '</' . $tag . '>';
    }

    /**
     * An HTML mark separates its children's Markdown runs from enclosing runs.
     *
     * @param string $tag
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string> $base
     *
     * @return string
     */
    private function htmlMark(string $tag, Node $node, array $base): string
    {
        $boundary = $this->htmlBoundary;
        $this->htmlBoundary = true;
        try {
            return $this->element($tag, $node, $base);
        } finally {
            $this->htmlBoundary = $boundary;
        }
    }

    /**
     * A delimiter run inside a run of the same delimiter would close the outer one, and adjacent star runs can pair in
     * a different order from the source marks (carve#7048), so such a mark takes the HTML element.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $delimiter
     * @param string $tag
     * @param array<string> $base
     *
     * @return string
     */
    private function delimitedNode(Node $node, string $delimiter, string $tag, array $base = []): string
    {
        $clashes = $this->open !== [] && ($delimiter === '*' || $delimiter === '**'
            ? (in_array('*', $this->open, true) && !($delimiter === '**' && ($this->combinedStrong || $this->starSeparated)))
                || (in_array('**', $this->open, true) && !($delimiter === '*' && ($this->htmlBoundary || $this->starSeparated)))
            : in_array($delimiter, $this->open, true));
        if (MarkdownSyntax::hasAttributes($node->attrs()) || $clashes) {
            return $node->type === 'delete' ? $this->element($tag, $node, $base) : $this->htmlMark($tag, $node, $base);
        }
        $this->open[] = $delimiter;
        $previousCombinedStrong = $this->combinedStrong;
        $this->combinedStrong = $delimiter === '*' && count($node->children ?? []) === 1
            && ($node->children[0]->type ?? null) === 'strong';
        try {
            return MarkdownSyntax::delimited($this->inlines($node->children ?? []), $delimiter, $tag);
        } finally {
            $this->combinedStrong = $previousCombinedStrong;
            array_pop($this->open);
        }
    }

    /**
     * A delimiter run written next to a letter on one side and punctuation inside does not flank (CommonMark 6.2), so
     * such an emphasis is written with its HTML element instead.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $written
     * @param string $before
     * @param array<\MarkupCarve\Carve\Node> $list
     * @param int $next
     *
     * @return string
     */
    private function flankingSafe(Node $node, string $written, string $before, array $list, int $next): string
    {
        $delimiter = self::MARK_DELIMITERS[$node->type] ?? null;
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
        $nestedStrong = $node->type === 'emphasis' && str_starts_with($core, '**') && str_ends_with($core, '**');
        $openingInside = MarkdownSyntax::charAt($core, $nestedStrong ? 2 : 0);
        $closingInside = MarkdownSyntax::charBefore($core, strlen($core) - ($nestedStrong ? 2 : 0));
        if (MarkdownSyntax::flanks($before, $openingInside, true) && MarkdownSyntax::flanks($closingInside, $after, false)) {
            return $written;
        }

        return $lead . self::flankingFallback($node, $core) . $trail;
    }

    private function linkDestination(string $href, Node $node): string
    {
        $allowed = $this->x->allowedDestination(ExportText::stripBidi(MarkdownSyntax::clean($href)), $node);
        if (str_starts_with($allowed, '#')) {
            $slug = $this->slugs[MarkdownSyntax::safeDecode(substr($allowed, 1))] ?? null;
            if ($slug !== null) {
                return '#' . $slug;
            }
        }

        return MarkdownSyntax::destinationText($allowed);
    }

    /**
     * The Markdown title of a link or image: its own, its definition's, or its `title` attribute, as 0.1 wrote it.
     *
     * @param \MarkupCarve\Carve\Export\Exporter $x
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string|null
     */
    private static function linkTitle(Exporter $x, Node $node): ?string
    {
        $attrs = $node->attrs();
        $definitionAttrs = $x->linkDefinition($node)?->f['attrs'] ?? null;

        return $x->tooltip($node)
            ?? ($attrs instanceof Attrs ? $attrs->exact('title') : null)
            ?? ($definitionAttrs instanceof Attrs ? $definitionAttrs->exact('title') : null);
    }

    private function link(Node $node): string
    {
        $key = $node->f['key'] ?? null;
        if (is_string($key) && Exporter::isUnresolved($node)) {
            return '[' . $this->inlines($node->children ?? []) . '\]' . MarkdownSyntax::escapeText(Exporter::referenceLabel($node, $key));
        }
        if ($this->x->linkDepth > 0) {
            return $this->inlines($node->children ?? []);
        }
        $destination = $this->linkDestination(Exporter::str($node->f['href'] ?? ''), $node);
        $text = $this->x->insideLink(fn (): string => $this->inlines($node->children ?? []));
        $title = self::linkTitle($this->x, $node);

        $titled = $title === null ? '' : ' "' . MarkdownSyntax::escapeTitle($title) . '"';

        return '[' . $text . '](' . $destination . $titled . ')';
    }

    private function image(Node $node): string
    {
        $key = $node->f['key'] ?? null;
        $alt = MarkdownSyntax::escapeText(Exporter::str($node->f['alt'] ?? ''), true);
        if (is_string($key) && Exporter::isUnresolved($node)) {
            return '![' . $alt . '\]' . MarkdownSyntax::escapeText(Exporter::referenceLabel($node, $key));
        }
        $src = ExportText::stripBidi(MarkdownSyntax::clean(Exporter::str($node->f['src'] ?? '')));
        $src = MarkdownSyntax::destinationText($this->x->allowedDestination($src, $node));
        $title = self::linkTitle($this->x, $node);

        return $title === null
            ? '![' . $alt . '](' . $src . ')'
            : '![' . $alt . '](' . $src . ' "' . MarkdownSyntax::escapeTitle($title) . '")';
    }

    private function autolink(Node $node): string
    {
        $href = Exporter::str($node->f['href'] ?? '');
        $label = MarkdownSyntax::clean(isset($node->f['text']) ? Exporter::str($node->f['text']) : $href);
        if ($this->x->linkDepth > 0) {
            return MarkdownSyntax::escapeText($label);
        }
        $allowed = $this->x->allowedDestination(ExportText::stripBidi(MarkdownSyntax::clean($href)), $node);
        $title = Exporter::attrValue($node->attrs(), 'title');
        if ($title !== null) {
            return '[' . MarkdownSyntax::escapeText($label) . '](' . MarkdownSyntax::destinationText($allowed)
                . ' "' . MarkdownSyntax::escapeTitle($title) . '")';
        }
        if ($allowed === $label && preg_match('/^[A-Za-z][A-Za-z0-9+.-]{1,31}:[^<>\s\\\\]+$/u', $label) === 1) {
            return '<' . $label . '>';
        }
        if (
            $allowed === 'mailto:' . $label
            && preg_match('/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/', $label) === 1
        ) {
            return '<' . $label . '>';
        }

        return '[' . MarkdownSyntax::escapeText($label) . '](' . MarkdownSyntax::destinationText($allowed) . ')';
    }

    private function inline(Node $node): string
    {
        $profile = $this->profile;
        if ($profile !== null && !$profile->allowsInline($node)) {
            $this->x->profileLoss($node);

            return MarkdownSyntax::escapeText(self::profileText($profile->plainInline($node)), $this->x->linkDepth > 0);
        }
        $element = self::ELEMENTS[$node->type] ?? null;
        if ($element !== null) {
            return $this->element($element[0], $node, $element[1]);
        }

        $method = self::INLINE_METHODS[$node->type] ?? null;

        return $method === null ? '' : $this->{$method}($node);
    }

    private function inlineText(Node $node): string
    {
        $f = $node->f;

        $value = Exporter::str($f['value'] ?? '');

        $paired = $this->underscorePairs === null ? null : $this->underscorePairs[spl_object_id($node)] ?? null;

        return MarkdownSyntax::escapeText($value, $this->x->linkDepth > 0, $paired, $this->autolinksOf($node));
    }

    private function inlineEmphasis(Node $node): string
    {
        return $this->delimitedNode($node, '*', 'em');
    }

    private function inlineStrong(Node $node): string
    {
        return $this->delimitedNode($node, '**', 'strong');
    }

    private function inlineStrike(Node $node): string
    {
        return $this->delimitedNode($node, '~~', 'del');
    }

    private function inlineDelete(Node $node): string
    {
        $written = $this->delimitedNode($node, '~~', 'del', ['critic-delete']);

        return (string)preg_replace('/^(\p{White_Space}*)<del>/u', '$1<del class="critic-delete">', $written, 1);
    }

    private function inlineCode(Node $node): string
    {
        $f = $node->f;

        return MarkdownSyntax::codeSpan(Exporter::str($f['value'] ?? ''));
    }

    private function inlineLiteralInline(Node $node): string
    {
        $f = $node->f;

        return MarkdownSyntax::escapeText(
            Exporter::str($f['value'] ?? ''),
            paired: $this->pairsOf($node),
            autolinks: $this->autolinksOf($node),
        );
    }

    private function inlineInlineFootnote(Node $node): string
    {
        $id = spl_object_id($node);
        if (isset($this->inlineNotes[$id])) {
            return '[^' . $this->inlineNotes[$id]['key'] . ']';
        }
        while (isset($this->reservedFootnoteKeys[$this->nextInlineNote])) {
            $this->nextInlineNote++;
        }
        $key = (string)$this->nextInlineNote++;
        $this->reservedFootnoteKeys[$key] = true;
        $body = $this->x->outsideLinks(fn (): string => $this->inlines($node->children ?? []));
        $definition = MarkdownSyntax::withMarker('[^' . $key . ']: ', MarkdownSyntax::paragraphText($body) . "\n\n", 4);
        $this->inlineNotes[$id] = ['key' => $key, 'definition' => $definition];

        return '[^' . $key . ']';
    }

    private function inlineSymbol(Node $node): string
    {
        $name = Exporter::str($node->f['name'] ?? '');

        return MarkdownSyntax::escapeText(':' . $name . ':', paired: $this->pairsOf($node), autolinks: $this->autolinksOf($node));
    }

    private function inlineMention(Node $node): string
    {
        $f = $node->f;
        $name = Exporter::str($f['target'] ?? '');

        return $this->social($node, true, $name, isset($f['label']) ? Exporter::str($f['label']) : '@' . $name);
    }

    private function inlineTag(Node $node): string
    {
        $name = Exporter::str($node->f['name'] ?? '');

        return $this->social($node, false, $name, '#' . $name);
    }

    /**
     * C2-H-126: a mention or a tag is a link where `social` gives a URL for it, as in the HTML render.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param bool $mention
     * @param string $name
     * @param string $label
     *
     * @return string
     */
    private function social(Node $node, bool $mention, string $name, string $label): string
    {
        $url = !$this->x->social || $this->x->linkDepth > 0 || ($this->profile !== null && !$this->profile->allowsType('link'))
            ? null : $this->x->socialUrl($mention, $name);
        if ($url === null) {
            return MarkdownSyntax::escapeText($label, paired: $this->pairsOf($node), autolinks: $this->autolinksOf($node));
        }

        return '[' . MarkdownSyntax::escapeText($label, true) . '](' . $this->linkDestination($url, $node) . ')';
    }

    private function inlineInlineExtension(Node $node): string
    {
        return $this->x->extensionOutput($node, fn (): string => $this->inlines(Exporter::extensionContent($node, false)));
    }

    private function inlineCriticComment(Node $node): string
    {
        $f = $node->f;

        return '<span class="critic-comment">' . MarkdownSyntax::escapeText(Exporter::str($f['value'] ?? '')) . '</span>';
    }

    private function inlineCaptionNumber(Node $node): string
    {
        $f = $node->f;

        return is_int($f['n'] ?? null) ? (string)$f['n'] : '#';
    }

    private function inlineCitationGroup(Node $node): string
    {
        $f = $node->f;

        return MarkdownSyntax::escapeText(
            Exporter::str($f['raw'] ?? ''),
            paired: $this->pairsOf($node),
            autolinks: $this->autolinksOf($node),
        );
    }

    private function inlineSmartPunctuation(Node $node): string
    {
        return MarkdownSyntax::escapeText($this->x->smartText($node));
    }

    private function inlineNonBreakingSpace(Node $node): string
    {
        return "\u{00A0}";
    }

    private function inlineSoftBreak(Node $node): string
    {
        return $this->singleLine > 0 ? ' ' : "\n";
    }

    private function inlineHardBreak(Node $node): string
    {
        return $this->singleLine > 0 ? '<br>' : "\\\n";
    }

    private function span(Node $node): string
    {
        $abbr = Exporter::attrValue($node->attrs(), 'abbr');
        if ($abbr === null) {
            return $this->inlines($node->children ?? []);
        }
        $this->abbrDepth++;
        try {
            $inner = $this->inlines($node->children ?? []);
        } finally {
            $this->abbrDepth--;
        }
        if ($abbr === '' || !$this->x->drawDerived($node, $abbr)) {
            return $inner;
        }

        return '<abbr title="' . MarkdownSyntax::escapeAttribute($abbr) . '">' . $inner . '</abbr>';
    }

    private function math(Node $node): string
    {
        $f = $node->f;
        $value = MarkdownSyntax::escapeHtml(Exporter::str($f['value'] ?? ''));
        $display = ($f['display'] ?? false) === true;
        $number = $display && isset($f['number'])
            ? ' ' . MarkdownSyntax::escapeText(Exporter::str($f['numberPrefix'] ?? '')) . ' ' . Exporter::str($f['number']) : '';

        return ($display ? '$$' . $value . '$$' : '$' . $value . '$') . $number;
    }

    private function xref(Node $node): string
    {
        [$text, $resolved] = $this->x->xrefText($node);
        if (!$resolved) {
            $key = MarkdownSyntax::escapeHtml(Exporter::str($node->f['key'] ?? ''));
            if ($this->x->linkDepth > 0) {
                $key = MarkdownSyntax::escapeLabelBrackets($key);
            }

            return '</#' . $key . '>';
        }
        $slug = $this->slugs[MarkdownSyntax::safeDecode(substr(Exporter::str($node->f['href'] ?? ''), 1))] ?? null;
        if ($this->x->linkDepth > 0 || $slug === null) {
            return MarkdownSyntax::escapeText($text);
        }

        return '[' . MarkdownSyntax::escapeText($text) . '](#' . $slug . ')';
    }

    private function footnoteRef(Node $node): string
    {
        $raw = Exporter::str($node->f['key'] ?? '');
        $key = MarkdownSyntax::escapeHtml($raw);
        if (Exporter::noteNumber($node) === null && !isset($this->footnotes[$raw])) {
            return '\[^' . str_replace('\\', '\\\\', $key) . '\]';
        }

        return '[^' . $key . ']';
    }

    private function abbreviation(Node $node): string
    {
        $term = MarkdownSyntax::escapeHtml(Exporter::str($node->f['key'] ?? ''));
        $expansion = $node->f['expansion'] ?? null;
        if ($this->abbrDepth > 0 || !is_string($expansion) || !$this->x->drawDerived($node, $expansion)) {
            return $term;
        }

        return '<abbr title="' . MarkdownSyntax::escapeAttribute($expansion) . '">' . $term . '</abbr>';
    }

    private function ruby(Node $node): string
    {
        $out = '<ruby' . MarkdownSyntax::htmlAttributes($node->attrs()) . '>';
        foreach (PlainText::nodes($node->f['pairs'] ?? []) as $pair) {
            $out .= $this->inlines(PlainText::nodes($pair->f['base'] ?? [])) . '<rp>(</rp><rt>'
                . $this->inlines(PlainText::nodes($pair->f['annotation'] ?? [])) . '</rt><rp>)</rp>';
        }

        return $out . '</ruby>';
    }

    private function rawInline(Node $node): string
    {
        if (($node->f['format'] ?? null) !== 'html') {
            $this->x->rawDropped($node, false);

            return '';
        }
        $this->x->loss($node, 'raw-html-escaped', 'Escaped raw HTML in Markdown');

        return MarkdownSyntax::escapeRawHtml(Exporter::str($node->f['value'] ?? ''));
    }

    /**
     * The blocks of a container.
     *
     * @param array<\MarkupCarve\Carve\Node> $list
     *
     * @return string
     */
    private function blocks(array $list): string
    {
        $run = new BlockRun();
        $this->writeBlocks($run, $list);

        return $run->out;
    }

    /**
     * Two lists in a row keep apart only where their markers differ, so the second of two lists with the same bullet or
     * delimiter takes the other one. A flattened container writes its blocks into the same run, so a list after it
     * compares with the last block it wrote.
     *
     * @param \MarkupCarve\Carve\Export\BlockRun $run
     * @param array<\MarkupCarve\Carve\Node> $list
     *
     * @return void
     */
    private function writeBlocks(BlockRun $run, array $list): void
    {
        $this->x->nested(function () use ($run, $list): void {
            foreach ($list as $node) {
                $this->writeBlock($run, $node);
            }
        });
    }

    private function writeBlock(BlockRun $run, Node $node): void
    {
        $flat = self::FLATTENED[$node->type] ?? null;
        if ($flat !== null && $this->profileAdmits($node)) {
            $this->writeFlat($run, $node, $flat);
        } elseif ($node->type === 'list') {
            $mark = self::listMark($node);
            $used = $run->previous === $mark ? self::alternateMark($mark) : $mark;
            $run->out .= $this->block($node, $used);
            $run->previous = $used;
        } else {
            $this->writeText($run, $this->block($node));
        }
    }

    /**
     * A flattened container keeps its sibling run, with optional source comments around that run.
     *
     * @param \MarkupCarve\Carve\Export\BlockRun $run
     * @param \MarkupCarve\Carve\Node $node
     * @param string $flat
     *
     * @return void
     */
    private function writeFlat(BlockRun $run, Node $node, string $flat): void
    {
        $markers = $this->carrierMarkers($node);
        $protectedAdmonition = $markers !== null && $node->type === 'admonition';
        if ($markers === null || $node->type !== 'admonition') {
            $this->attributesLoss($node);
        }
        if ($markers !== null) {
            $run->out .= $markers[0];
            $this->carrierDepth++;
        }
        if ($protectedAdmonition) {
            $this->admonitionDepth++;
        }
        try {
            $this->{$flat}($node, $run);
        } finally {
            if ($markers !== null) {
                $this->carrierDepth--;
            }
            if ($protectedAdmonition) {
                $this->admonitionDepth--;
            }
        }
        if ($markers !== null) {
            $run->out .= $markers[1];
            $run->previous = null;
        }
    }

    private function writeText(BlockRun $run, string $written): void
    {
        if ($written === '') {
            return;
        }
        $run->out .= $written;
        $run->previous = null;
    }

    /**
     * Whether the profile lets a container write its blocks, rather than its degraded text.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    private function profileAdmits(Node $node): bool
    {
        return $this->profile === null || $this->x->allowsExportBlock($node, $this->profile);
    }

    private function attributesLoss(Node $node): void
    {
        if (isset(self::ATTRIBUTE_BLOCKS[$node->type]) && MarkdownSyntax::hasAttributes($node->attrs())) {
            $this->x->loss($node, 'markdown-attributes-dropped', 'Dropped block attributes in Markdown');
        }
    }

    /**
     * A flattened container written on its own, outside a run of its siblings.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private function flattened(Node $node): string
    {
        $run = new BlockRun();
        $this->writeBlock($run, $node);

        return $run->out;
    }

    /**
     * The canonical writer supplies source fences, so the carrier follows every container spelling.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    private static function carriesSourceFence(Node $node): bool
    {
        if ($node->type === 'div') {
            return ListTableMarkdown::divAsTable($node) === null;
        }

        return in_array($node->type, ['admonition', 'directive', 'line_block', 'figure_group'], true);
    }

    /**
     * The carrier comments before and after `$node`, or null where it is not carried.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array{string, string}|null
     */
    private function carrierMarkers(Node $node): ?array
    {
        if (!$this->roundtrip || !self::carriesSourceFence($node)) {
            return null;
        }
        // The GFM importer pairs admonitions only; an inner unsupported pair would invalidate its outer pair.
        if ($this->admonitionDepth > 0 && $node->type !== 'admonition') {
            return null;
        }
        $bodyless = clone $node;
        $bodyless->children = [];
        $document = new Node('document', [$bodyless]);
        $document->f['astVersion'] = AstVersion::CURRENT;
        try {
            $source = Engine::write($document);
        } catch (Throwable) {
            return null;
        }

        return (new MarkdownCarrierLines())->markers($source, $this->carrierDepth);
    }

    /**
     * A figure group is written as panels, but its source fence still brackets those panels.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private function carriedFigure(Node $node): string
    {
        $markers = $this->carrierMarkers($node);
        if ($markers === null) {
            if ($this->admonitionDepth > 0) {
                $this->x->loss($node, 'markdown-container-flattened', 'Flattened a container in Markdown');
            }

            return $this->blockFigureGroup($node);
        }
        $this->carrierDepth++;
        $body = '';
        try {
            foreach ($node->children ?? [] as $child) {
                $body .= $this->panel($child);
            }
        } finally {
            $this->carrierDepth--;
        }
        $caption = ($node->f['caption'] ?? null) instanceof Node ? $node->f['caption'] : null;
        if ($caption !== null) {
            $this->x->loss($node, 'markdown-caption-flattened', 'Flattened a caption in Markdown');
        }
        $captionLine = $caption === null ? '' : MarkdownSyntax::strongLine($this->captionText($caption));

        return $markers[0] . $body . $markers[1] . $captionLine;
    }

    /**
     * A line block is not flattened by the writer, but its Markdown lines still lose the container.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private function carriedLineBlock(Node $node): string
    {
        $body = $this->lineBlock($node);
        $markers = $this->carrierMarkers($node);
        if ($markers === null && $this->admonitionDepth > 0) {
            $this->x->loss($node, 'markdown-container-flattened', 'Flattened a container in Markdown');
        }

        return $markers === null ? $body : $markers[0] . $body . $markers[1];
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array<string, mixed>
     */
    private static function marker(Node $node): array
    {
        $marker = $node->f['marker'] ?? [];

        return is_array($marker) ? $marker : [];
    }

    private static function listMark(Node $node): string
    {
        $marker = self::marker($node);
        if (($marker['kind'] ?? null) === 'ordered') {
            return ($marker['delimiter'] ?? null) === ')' ? ')' : '.';
        }
        $char = $marker['char'] ?? null;

        return $char === '*' || $char === '+' ? $char : '-';
    }

    private static function alternateMark(string $mark): string
    {
        return match ($mark) {
            '.' => ')',
            ')' => '.',
            '-' => '*',
            default => '-',
        };
    }

    private function block(Node $node, ?string $mark = null): string
    {
        $profile = $this->profile;
        if ($profile !== null && !$this->x->allowsExportBlock($node, $profile)) {
            if (!HtmlRenderer::visible($node)) {
                $this->x->reportSilentProfile($node, $profile);

                return '';
            }
            $this->x->profileLoss($node);
            $paragraphs = array_map(
                self::degradedParagraph(...),
                $profile->degradedParagraphs($node),
            );

            return $paragraphs === [] ? '' : implode("\n\n", $paragraphs) . "\n\n";
        }
        if ($profile !== null && $node->type === 'paragraph' && !HtmlRenderer::visible($node)) {
            $this->x->reportSilentProfile($node, $profile);

            return '';
        }
        if ($this->roundtrip && $node->type === 'figure_group') {
            $this->attributesLoss($node);

            return $this->carriedFigure($node);
        }
        if ($this->roundtrip && $node->type === 'line_block') {
            $this->attributesLoss($node);

            return $this->carriedLineBlock($node);
        }
        if ($node->type === 'list' && $mark !== null) {
            $this->attributesLoss($node);

            return $this->list($node, $mark);
        }
        if (isset(self::FLATTENED[$node->type])) {
            return $this->flattened($node);
        }
        $this->attributesLoss($node);
        $method = self::BLOCK_METHODS[$node->type] ?? null;

        return $method === null ? '' : $this->{$method}($node);
    }

    private function flatSection(Node $node, BlockRun $run): void
    {
        $this->writeBlocks($run, $node->children ?? []);
    }

    private function flatTitled(Node $node, BlockRun $run): void
    {
        $this->writeText($run, $this->titleLines($node));
        $this->writeBlocks($run, $node->children ?? []);
    }

    private function blockParagraph(Node $node): string
    {
        $caption = ($node->f['caption'] ?? null) instanceof Node ? $node->f['caption'] : null;

        return $this->captioned($node, MarkdownSyntax::paragraphText($this->inlines($node->children ?? [])) . "\n\n", $caption, "\n");
    }

    /**
     * C2-A-222: a leaf extension with no handler is its label, as an inline extension is its content.
     */
    private function leafExtension(Node $node): string
    {
        $text = MarkdownSyntax::paragraphText($this->inlines($node->children ?? []));

        return $text === '' ? '' : $text . "\n\n";
    }

    private function blockCodeBlock(Node $node): string
    {
        $caption = ($node->f['caption'] ?? null) instanceof Node ? $node->f['caption'] : null;

        return $this->captioned($node, $this->codeBlock($node), $caption, "\n");
    }

    private function blockBlockQuote(Node $node): string
    {
        $caption = ($node->f['caption'] ?? null) instanceof Node ? $node->f['caption'] : null;

        $this->quoteDepth++;
        try {
            $quoted = MarkdownSyntax::quote($this->blocks($node->children ?? []));
        } finally {
            $this->quoteDepth--;
        }

        return $this->captioned($node, $quoted, $caption, "\n\n");
    }

    private function blockList(Node $node): string
    {
        return $this->list($node, self::listMark($node));
    }

    private function blockThematicBreak(Node $node): string
    {
        return "---\n\n";
    }

    private function blockTable(Node $node): string
    {
        $caption = ($node->f['caption'] ?? null) instanceof Node ? $node->f['caption'] : null;

        return $this->table($node, $caption);
    }

    private function blockFigureGroup(Node $node): string
    {
        $caption = ($node->f['caption'] ?? null) instanceof Node ? $node->f['caption'] : null;

        return $this->figureGroup($node, $caption);
    }

    private function flatInclude(Node $node, BlockRun $run): void
    {
        if ($node->children !== null) {
            $this->writeBlocks($run, $node->children);

            return;
        }
        $caption = ($node->f['caption'] ?? null) instanceof Node ? $node->f['caption'] : null;
        $text = MarkdownSyntax::paragraphText(MarkdownSyntax::escapeText($this->x->unexpandedInclude($node))) . "\n\n";
        $this->writeText($run, $this->captioned($node, $text, $caption, "\n"));
    }

    private function flatBlockExtension(Node $node, BlockRun $run): void
    {
        if ($this->x->hasExtensionExporter($node)) {
            $this->writeText($run, $this->x->extensionOutput($node, function () use ($node): string {
                $fallback = new BlockRun();
                $this->flatExtensionFallback($node, $fallback);

                return $fallback->out;
            }));

            return;
        }
        $this->flatExtensionFallback($node, $run);
    }

    private function flatExtensionFallback(Node $node, BlockRun $run): void
    {
        $table = ListTableMarkdown::asTable($node);
        if ($table === null) {
            $this->writeBlocks($run, Exporter::extensionContent($node, true));

            return;
        }
        $props = $node->f['props'] ?? null;
        $label = is_array($props) && is_string($props['label'] ?? null)
            ? MarkdownSyntax::strongLine(MarkdownSyntax::escapeText($props['label']))
            : '';
        $this->writeText($run, $label . $this->blockTable($table));
    }

    private function blockAbbreviationDef(Node $node): string
    {
        $f = $node->f;

        return '*[' . MarkdownSyntax::escapeHtml(Exporter::str($f['key'] ?? '')) . ']: '
            . MarkdownSyntax::escapeHtml(Exporter::str($f['expansion'] ?? '')) . "\n\n";
    }

    private function flatDiv(Node $node, BlockRun $run): void
    {
        $table = ListTableMarkdown::divAsTable($node);
        if ($table !== null) {
            $group = $node->f['groupLabel'] ?? null;
            $label = is_string($group) ? MarkdownSyntax::strongLine(MarkdownSyntax::escapeText($group)) : '';
            $this->writeText($run, $label . $this->blockTable($table));

            return;
        }
        $this->x->loss($node, 'markdown-container-flattened', 'Flattened a container in Markdown');
        $this->flatTitled($node, $run);
    }

    private function lineBlock(Node $node): string
    {
        $lines = [];
        foreach ($node->children ?? [] as $line) {
            if ($line->type !== 'line') {
                continue;
            }
            $children = $line->children ?? [];
            if ($children !== [] && $children[count($children) - 1]->type === 'hard_break') {
                array_pop($children);
            }
            $lines[] = MarkdownSyntax::paragraphText($this->verseLine($children));
        }

        return $lines === [] ? '' : implode("\\\n", $lines) . "\n\n";
    }

    private function flatDefinitionList(Node $node, BlockRun $run): void
    {
        foreach ($node->children ?? [] as $child) {
            if ($child->type === 'definition_term') {
                $this->writeText($run, MarkdownSyntax::strongLine($this->inlines($child->children ?? [])));
            } elseif ($child->type === 'definition_description') {
                $this->writeBlocks($run, $child->children ?? []);
            }
        }
    }

    private function figureGroup(Node $node, ?Node $caption): string
    {
        $out = '';
        foreach ($node->children ?? [] as $child) {
            $out .= $this->panel($child);
        }
        if ($caption !== null) {
            $this->x->loss($node, 'markdown-caption-flattened', 'Flattened a caption in Markdown');
            $out .= MarkdownSyntax::strongLine($this->captionText($caption));
        }

        return $out;
    }

    private function rawBlock(Node $node): string
    {
        if (($node->f['format'] ?? null) !== 'html') {
            $this->x->rawDropped($node, true);

            return '';
        }
        $this->x->loss($node, 'raw-html-escaped', 'Escaped raw HTML in Markdown');

        $text = MarkdownSyntax::rawParagraphs(MarkdownSyntax::escapeRawHtml(Exporter::str($node->f['value'] ?? '')));
        if ($this->quoteDepth > 0) {
            $text = str_ends_with($text, "\n") ? substr($text, 0, -1) : $text;
        } else {
            $text = rtrim($text, " \t\n");
        }

        return $text . "\n\n";
    }

    private function linkDefinition(Node $node): string
    {
        $key = Exporter::str($node->f['key'] ?? '');
        if (isset($this->referenced[$key])) {
            return '';
        }
        $allowed = $this->x->allowedDestination(ExportText::stripBidi(MarkdownSyntax::clean(Exporter::str($node->f['href'] ?? ''))), $node);
        $href = $allowed === '' ? '<>' : MarkdownSyntax::destinationText($allowed);
        $tooltip = $node->f['tooltip'] ?? null;
        $title = is_string($tooltip) ? ' "' . MarkdownSyntax::escapeTitle($tooltip) . '"' : '';

        return '[' . preg_replace('/[\[\]\\\\]/', '\\\\$0', $key) . ']: ' . $href . $title . "\n\n";
    }

    private function titleLines(Node $node): string
    {
        $title = $node->f['title'] ?? null;
        $out = is_array($title)
            ? MarkdownSyntax::strongLine($this->oneLine(fn (): string => $this->inlines(self::unwrapStrong(PlainText::nodes($title)))))
            : '';
        $label = $node->f['groupLabel'] ?? null;
        if (is_string($label) && $label !== '') {
            $out .= MarkdownSyntax::strongLine(MarkdownSyntax::escapeText($label));
        }

        return $out;
    }

    private function captionText(Node $caption): string
    {
        return MarkdownSyntax::trimSpace($this->oneLine(function () use ($caption): string {
            $parts = [];
            foreach ($caption->children ?? [] as $child) {
                $parts[] = $child->type === 'paragraph'
                    ? $this->inlines($child->children ?? [])
                    : MarkdownSyntax::trimSpace($this->blocks([$child]));
            }

            return implode(' ', $parts);
        }));
    }

    /**
     * A host with its caption after it, as a paragraph of its own; Markdown has no caption, so this is reported.
     *
     * @param \MarkupCarve\Carve\Node $host
     * @param string $written
     * @param \MarkupCarve\Carve\Node|null $caption
     * @param string $separator
     *
     * @return string
     */
    private function captioned(Node $host, string $written, ?Node $caption, string $separator): string
    {
        if ($caption === null) {
            return $written;
        }
        $this->x->loss($host, 'markdown-caption-flattened', 'Flattened a caption in Markdown');

        // CARVE-P11-025: the flattened caption starts a line, so it is protected like a paragraph line.
        return MarkdownSyntax::trimEndSpace($written) . $separator
            . MarkdownSyntax::protectLine($this->captionText($caption), true) . "\n\n";
    }

    /**
     * A panel of a figure group: the host, then its caption emphasized, subordinate to the group's bold one.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private function panel(Node $node): string
    {
        $caption = in_array($node->type, ['paragraph', 'code_block', 'block_quote'], true) && ($node->f['caption'] ?? null) instanceof Node
            ? $node->f['caption'] : null;
        if ($caption === null) {
            return $this->block($node);
        }
        $this->x->loss($node, 'markdown-caption-flattened', 'Flattened a caption in Markdown');
        $text = MarkdownSyntax::trimSpace(MarkdownSyntax::delimited($this->captionText($caption), '*', 'em'));
        unset($node->f['caption']);
        try {
            $host = $this->block($node);
        } finally {
            $node->f['caption'] = $caption;
        }

        return $host . ($text === '' ? '' : $text . "\n\n");
    }

    private function heading(Node $node): string
    {
        $inline = $this->oneLine(fn (): string => $this->inlines($node->children ?? []));
        $text = MarkdownSyntax::trimSpace((string)preg_replace('/[\r\n]+/', ' ', $inline));
        // A closing run of `#` would be read as the optional closing sequence.
        $text = (string)preg_replace('/(^|[ \t])(#+)$/D', '$1\\\\$2', $text);
        $level = $node->f['level'] ?? 1;

        return str_repeat('#', min(is_int($level) ? $level : 1, 6)) . ($text === '' ? '' : ' ' . $text) . "\n\n";
    }

    /**
     * The info string of a fence: the language, the title in quotes where there is a language, and the group label.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private function fenceInfo(Node $node): string
    {
        $token = preg_split('/[ \t\n]/', MarkdownSyntax::clean(Exporter::str($node->f['syntax'] ?? '')))[0] ?? '';
        // An attribute line's title wins over the one in the fence header, as in HTML.
        $title = Exporter::attrValue($node->attrs(), 'title');
        if ($title === null && is_array($node->f['title'] ?? null)) {
            $title = $this->x->plainInlineText(PlainText::nodes($node->f['title']));
        }
        $info = $token;
        if ($title !== null && $token !== '') {
            $info .= ' "' . MarkdownSyntax::escapeTitle($title) . '"';
        } elseif ($title !== null) {
            $this->x->loss($node, 'fence-title-dropped', 'Dropped a code fence title without a language in Markdown');
        }
        $label = Exporter::str($node->f['groupLabel'] ?? '');

        return $label === '' ? $info : $info . ' [' . str_replace(['[', ']'], '', MarkdownSyntax::clean($label)) . ']';
    }

    private function codeBlock(Node $node): string
    {
        $content = MarkdownSyntax::clean(Exporter::str($node->f['value'] ?? ''));
        $info = $this->fenceInfo($node);
        $delimiter = CodeFence::safe($content, str_contains($info, '`') ? '~' : '`');
        $body = $content === '' || str_ends_with($content, "\n") ? $content : $content . "\n";

        $separator = $delimiter[0] === '~' && str_starts_with($info, '~') ? ' ' : '';

        return $delimiter . $separator . $info . "\n" . $body . $delimiter . "\n\n";
    }

    private function list(Node $node, string $mark): string
    {
        $marker = self::marker($node);
        $ordered = ($marker['kind'] ?? null) === 'ordered';
        $style = $marker['style'] ?? null;
        if ($ordered && is_string($style) && $style !== '1') {
            $this->x->loss($node, 'list-style-dropped', 'Dropped the ordered list style "' . $style . '" in Markdown');
        }
        $tight = ($node->f['spacing'] ?? null) === 'tight';
        $counter = is_int($marker['start'] ?? null) ? $marker['start'] : 1;
        $out = '';
        foreach ($node->children ?? [] as $at => $item) {
            if (!$tight && $at > 0) {
                $out .= "\n";
            }
            $prefix = $ordered ? ($counter++) . $mark . ' ' : $mark . ' ';
            $pad = strlen($prefix);
            $prefix .= self::taskBox($item);
            $children = $item->children ?? [];
            $out .= MarkdownSyntax::withMarker(
                $prefix,
                $this->itemContent($children, $tight),
                $pad,
            );
        }

        return $out . "\n";
    }

    private static function taskBox(Node $item): string
    {
        $task = $item->f['task'] ?? null;
        if (!is_array($task)) {
            return '';
        }

        return ($task['mark'] ?? null) === 'x' || ($task['mark'] ?? null) === 'X' ? '[x] ' : '[ ] ';
    }

    /**
     * The blocks of an item; a tight item drops the blank line between two blocks wherever the second interrupts.
     *
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param bool $tight
     *
     * @return string
     */
    private function itemContent(array $children, bool $tight): string
    {
        $out = '';
        $above = null;
        $aboveWritten = '';
        $run = new BlockRun();
        foreach ($children as $child) {
            $run->out = '';
            $this->writeBlock($run, $child);
            $written = $run->out;
            if ($written === '') {
                continue;
            }
            if ($tight && $child->type === 'thematic_break' && ($above === 'paragraph' || $above === 'block_quote')) {
                $written = "***\n\n";
            }
            if (
                ($tight || $above === 'list') && str_ends_with($out, "\n\n")
                && MarkdownSyntax::separatorCanGo(
                    $written,
                    isset(self::TABLE_MAY_FOLLOW[$above]),
                    $above === 'code_block' || $above === 'thematic_break' || $above === 'heading',
                    $aboveWritten,
                )
            ) {
                $out = substr($out, 0, -1);
            }
            $out .= $written;
            $above = $child->type;
            $aboveWritten = $written;
        }

        return $out;
    }

    private function cellText(Node $cell): string
    {
        $text = $this->oneLine(function () use ($cell): string {
            $parts = [];
            foreach ($cell->children ?? [] as $child) {
                $parts[] = $child->type === 'cell_paragraph' ? $this->inlines($child->children ?? []) : $this->cellBlockText($child);
            }

            return implode(' ', $parts);
        });

        return self::escapePipes(MarkdownSyntax::trimSpace(str_replace(["\r", "\n"], ' ', $text)));
    }

    private function cellBlockText(Node $child): string
    {
        if ($child->type === 'code_block') {
            $content = (string)preg_replace('/\r\n|\r|\n/', ' ', Exporter::str($child->f['value'] ?? ''));

            $special = preg_match('/[\\\\`*~\[\]_<&]/', $content) === 1;

            return MarkdownSyntax::trimSpace($special ? MarkdownSyntax::escapeText($content) : MarkdownSyntax::clean($content));
        }

        return (string)preg_replace('/\n+/', ' ', MarkdownSyntax::trimSpace($this->blocks([$child])));
    }

    /**
     * GFM splits a row on every `|` that no backslash escapes, code spans included.
     *
     * @param string $cell
     *
     * @return string
     */
    public static function escapePipes(string $cell): string
    {
        return str_replace('|', '\\|', $cell);
    }

    /**
     * @param \MarkupCarve\Carve\Node $row
     * @param bool $isHeader
     *
     * @return array<string>
     */
    private function tableCells(Node $row, bool $isHeader): array
    {
        $cells = [];
        foreach ($row->children ?? [] as $cell) {
            $source = isset($cell->f['span']) ? ListTableMarkdown::spanSource($cell) : null;
            if ($source !== null || ($cell->f['colspan'] ?? 1) > 1 || ($cell->f['rowspan'] ?? 1) > 1) {
                $this->x->loss($source ?? $cell, 'table-span-flattened', 'Flattened a spanned table cell while rendering markdown');
            }
            if (!$isHeader && ($cell->f['header'] ?? false) === true) {
                $this->x->loss($cell, 'table-header-cell-demoted', 'Wrote a header cell as an ordinary cell in Markdown');
            }
            $cells[] = isset($cell->f['span']) ? '' : $this->cellText($cell);
        }

        return $cells;
    }

    private function table(Node $node, ?Node $caption): string
    {
        [$header, $rows] = $this->tableRows($node);
        $columns = PlainText::nodes($node->f['columns'] ?? []);
        $width = max(count($columns), count($header ?? []), ...array_map('count', $rows ?: [[]]));
        $line = static fn (array $cells): string => '| ' . implode(' | ', array_pad($cells, $width, '')) . ' |';
        $align = self::alignRow($columns, $width, $header === null ? self::bodyAligns($node) : []);
        $out = $line($header ?? []) . "\n| " . implode(' | ', $align) . " |\n";
        foreach ($rows as $row) {
            $out .= $line($row) . "\n";
        }

        return $this->captioned($node, $out . "\n", $caption, "\n\n");
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $columns
     * @param int $width
     * @param array<int, mixed> $fallback
     *
     * @return array<string>
     */
    private static function alignRow(array $columns, int $width, array $fallback): array
    {
        $align = [];
        for ($at = 0; $at < $width; $at++) {
            $column = $columns[$at] ?? null;
            $value = $column?->f['resolvedAlign'] ?? $column?->f['align'] ?? $fallback[$at] ?? '';
            $align[] = self::ALIGN_ROW[is_string($value) ? $value : ''] ?? '---';
        }

        return $align;
    }

    /**
     * A table without a header row: each column takes the alignment of its first cell that has one, as 0.1 wrote it.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array<int, mixed>
     */
    private static function bodyAligns(Node $node): array
    {
        $aligns = [];
        foreach ($node->children ?? [] as $section) {
            foreach ($section->type === 'comment' ? [] : $section->children ?? [] as $row) {
                if ($row->type === 'comment') {
                    continue;
                }
                foreach ($row->children ?? [] as $at => $cell) {
                    $aligns[$at] ??= $cell->f['align'] ?? null;
                }
            }
        }

        return $aligns;
    }

    /**
     * The header row (the first row when it is all header cells) and the other rows.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array{0: array<string>|null, 1: array<array<string>>}
     */
    private function tableRows(Node $node): array
    {
        $header = null;
        $rows = [];
        foreach ($node->children ?? [] as $section) {
            foreach ($section->type === 'comment' ? [] : $section->children ?? [] as $row) {
                if ($row->type === 'comment') {
                    continue;
                }
                $isHeader = self::isHeaderRow($row);
                if ($isHeader && ($header !== null || $rows !== [])) {
                    $this->x->loss($row, 'table-header-row-demoted', 'Wrote a header row as an ordinary row in Markdown');
                }
                $cells = $this->tableCells($row, $isHeader);
                if ($isHeader && $header === null && $rows === []) {
                    $header = $cells;

                    continue;
                }
                $rows[] = $cells;
            }
        }

        return [$header, $rows];
    }

    private static function isHeaderRow(Node $row): bool
    {
        if ($row->children === null || $row->children === []) {
            return false;
        }
        foreach ($row->children as $cell) {
            if (($cell->f['header'] ?? false) !== true && !isset($cell->f['span'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Bold in a bold title line would close the run early.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function unwrapStrong(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node->type === 'strong' && !MarkdownSyntax::hasAttributes($node->attrs())) {
                array_push($out, ...self::unwrapStrong($node->children ?? []));
            } elseif ($node->type === 'inline_footnote') {
                $out[] = $node;
            } elseif ($node->children !== null) {
                $copy = clone $node;
                $copy->children = self::unwrapStrong($node->children);
                $out[] = $copy;
            } else {
                $out[] = $node;
            }
        }

        return $out;
    }

    private function footnoteSection(): string
    {
        if ($this->profile !== null && !$this->profile->allowsBlockType('footnote')) {
            return '';
        }
        $definitions = [];
        foreach (Exporter::footnoteDefinitions($this->x->document) as $child) {
            $body = $this->x->outsideLinks(fn (): string => $this->blocks($child->children ?? []));
            $definitions[spl_object_id($child)] = MarkdownSyntax::withMarker(
                '[^' . MarkdownSyntax::escapeHtml(Exporter::str($child->f['key'] ?? '')) . ']: ',
                $body,
                4,
            );
        }
        if ($definitions === [] && $this->inlineNotes === []) {
            return '';
        }

        return $this->orderedFootnoteSection($this->x->document, $definitions);
    }

    /**
     * @param \MarkupCarve\Carve\Node $root
     * @param array<int, string> $definitions
     */
    private function orderedFootnoteSection(Node $root, array $definitions): string
    {
        $out = '';
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            $id = spl_object_id($node);
            $out .= $definitions[$id] ?? $this->inlineNotes[$id]['definition'] ?? '';
            $children = [];
            self::appendSourceNodes($node->f['title'] ?? null, $children);
            self::appendSourceNodes($node->children, $children);
            self::appendSourceNodes($node->f['caption'] ?? null, $children);
            foreach ($node->f as $key => $value) {
                if ($key !== 'title' && $key !== 'caption') {
                    self::appendSourceNodes($value, $children);
                }
            }
            for ($at = count($children) - 1; $at >= 0; $at--) {
                $pending[] = $children[$at];
            }
        }

        return $out;
    }

    /**
     * @param mixed $value
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    private static function appendSourceNodes(mixed $value, array &$nodes): void
    {
        if ($value instanceof Node) {
            $nodes[] = $value;
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                self::appendSourceNodes($item, $nodes);
            }
        }
    }

    private function frontmatter(): string
    {
        if ($this->profile !== null && !$this->profile->allowsBlockType('frontmatter')) {
            return '';
        }
        foreach ($this->x->document->children ?? [] as $child) {
            if ($child->type !== 'frontmatter') {
                continue;
            }
            $value = Exporter::str($child->f['value'] ?? '');
            $value = str_ends_with($value, "\n") ? substr($value, 0, -1) : $value;
            $format = Exporter::str($child->f['format'] ?? '');

            return '---' . ($format === 'yaml' ? '' : $format) . "\n" . $value . "\n---\n\n";
        }

        return '';
    }

    private static function profileText(string $text): string
    {
        return html_entity_decode(str_replace(["<br>\n", "<br />\n"], "\n", $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function degradedParagraph(string $html): string
    {
        $rows = preg_split('~<br(?: /)?>\n~', $html) ?: [$html];
        $written = array_map(self::degradedRow(...), $rows);

        return implode("\\\n", $written);
    }

    private static function degradedRow(string $row): string
    {
        return MarkdownSyntax::paragraphText(MarkdownSyntax::escapeText(html_entity_decode($row, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * GFM's slug of the text of a heading: lower case, punctuation dropped, spaces as hyphens.
     *
     * @param \MarkupCarve\Carve\Node $heading
     *
     * @return string
     */
    private function gfmSlug(Node $heading): string
    {
        $text = $this->x->plainInlineText($heading->children ?? [], self::GFM_HEADING_TEXT);
        $text = (string)preg_replace('/^[ \t\n]+|[ \t\n]+$/u', '', Normalizer::normalize($text, Normalizer::FORM_C) ?: $text);
        $slug = mb_strtolower($text, 'UTF-8');

        return str_replace(' ', '-', (string)preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc} -]/u', '', $slug));
    }

    /**
     * The GFM slug of each heading with an id, in document order, with GFM's numbering of repeats.
     *
     * @return void
     */
    private function headingSlugs(): void
    {
        $counts = [];
        $this->slugsIn($this->x->document->children ?? [], $counts);
        foreach ($this->x->renderState()->notes as $note) {
            $this->slugsIn($note->children ?? [], $counts);
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $children
     * @param array<string, int> $counts The headings seen so far by GFM slug.
     */
    private function slugsIn(array $children, array &$counts): void
    {
        foreach ($children as $child) {
            if ($child->type === 'footnote') {
                continue;
            }
            if ($child->type === 'heading') {
                $attrs = $child->attrs();
                $id = $attrs instanceof Attrs && $attrs->id !== null ? $attrs->id : ($child->f['generatedId'] ?? null);
                $base = $this->gfmSlug($child);
                $seen = $counts[$base] ?? 0;
                $counts[$base] = $seen + 1;
                if (is_string($id) && !isset($this->slugs[$id])) {
                    $this->slugs[$id] = $seen === 0 ? $base : $base . '-' . $seen;
                }
            } elseif (isset(self::SLUG_CONTAINERS[$child->type]) && $child->children !== null) {
                $this->slugsIn($child->children, $counts);
            }
        }
    }

    private function collectKeys(): void
    {
        Exporter::eachNode($this->x->document, function (Node $node): void {
            $key = $node->f['key'] ?? null;
            if (is_string($key) && $node->type === 'footnote') {
                $this->footnotes[$key] = true;
                $this->reservedFootnoteKeys[$key] = true;
            } elseif (is_string($key) && $node->type === 'footnote_ref') {
                $this->reservedFootnoteKeys[$key] = true;
            } elseif (is_string($key) && ($node->type === 'link' || $node->type === 'image') && !Exporter::isUnresolved($node)) {
                $this->referenced[$key] = true;
            } elseif (!$this->autolinkCandidates) {
                $this->autolinkCandidates = self::mayAutolink($node);
            }
        });
    }

    /**
     * Whether a node's text could take part in a bare autolink; an inline extension's fallback is no child of the walk.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    private static function mayAutolink(Node $node): bool
    {
        if ($node->type === 'inline_extension') {
            return true;
        }
        $value = $node->type === 'text' || $node->type === 'literal_inline'
            ? Exporter::str($node->f['value'] ?? '') : self::inlineLiteral($node);

        return $value !== null && MarkdownAutolinks::isCandidate($value);
    }
}

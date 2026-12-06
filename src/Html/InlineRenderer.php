<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use Throwable;
use UnexpectedValueException;

/**
 * Inline nodes to HTML (C2-H-072 to C2-H-101).
 *
 * @internal
 */
final class InlineRenderer
{
    /**
     * Inline nodes with a fixed output.
     *
     * @var array<string, string>
     */
    private const FIXED = [
        'hard_break' => "<br>\n",
        'non_breaking_space' => '&nbsp;',
        'comment' => '',
        'citation' => '',
    ];

    /**
     * C2-H-203: the `softBreak` values.
     *
     * @var array<string, string>
     */
    private const SOFT_BREAKS = ['newline' => "\n", 'space' => ' ', 'br' => "<br>\n"];

    /**
     * The writer of each inline type, called with the node, its attributes, its language and the depth.
     *
     * @var array<string, string>
     */
    private const METHODS = [
        'smart_punctuation' => 'smart',
        'code' => 'code',
        'literal_inline' => 'literal',
        'math' => 'math',
        'raw_inline' => 'rawInline',
        'span' => 'span',
        'critic_comment' => 'criticComment',
        'link' => 'link',
        'autolink' => 'autolink',
        'image' => 'image',
        'footnote_ref' => 'noteMarkOf',
        'inline_footnote' => 'noteMarkOf',
        'xref' => 'xref',
        'abbreviation' => 'abbreviation',
        'mention' => 'social',
        'tag' => 'social',
        'symbol' => 'symbol',
        'caption_number' => 'captionNumber',
        'inline_extension' => 'extension',
        'citation_group' => 'citationGroup',
        'small_caps' => 'smallCaps',
        'ruby' => 'ruby',
    ];

    /**
     * C2-H-215: the innermost snippet use whose copy holds the open link.
     */
    private ?int $linkSnippet = null;

    private int $linkDepth = 0;

    /**
     * The `data-carve-ref-attrs` value of each definition, by object id.
     *
     * @var array<int, string>
     */
    private array $definitionText = [];

    private int $abbrSpan = 0;

    private string $moved = '';

    /**
     * C2-H-043: set for the text of one line block line; the lead holds until the first node of the line is written.
     */
    private bool $verse = false;

    private bool $verseLead = false;

    public ?Profile $profile = null;

    /**
     * @param \MarkupCarve\Carve\Options $o
     * @param \MarkupCarve\Carve\Html\RenderState $state
     * @param \MarkupCarve\Carve\Html\AttrWriter $aw
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     * @param \Closure(): \MarkupCarve\Carve\Extension\RenderHost $host
     */
    public function __construct(
        private Options $o,
        private RenderState $state,
        private AttrWriter $aw,
        private RenderLog $log,
        private Closure $host,
    ) {
    }

    /**
     * The content of a leaf: C2-H-069 drops one line break beside each comment-only line,
     * judged in each child list on its own (the oracle's reading; G-render-16).
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $depth Nesting level for the profile (C2-H-166).
     *
     * @return string
     */
    public function leaf(array $nodes, int $depth = 0): string
    {
        return $this->inlines($nodes, $depth);
    }

    /**
     * The content of a line of a line block, with its whitespace kept (C2-H-043).
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $depth
     *
     * @return string
     */
    public function verseLine(array $nodes, int $depth): string
    {
        $this->verse = true;
        $this->verseLead = true;
        try {
            return $this->inlines($nodes, $depth);
        } finally {
            $this->verse = false;
            $this->verseLead = false;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $depth
     * @param bool $nested
     * @param bool $insideElement
     *
     * @return string
     */
    public function inlines(array $nodes, int $depth = 0, bool $nested = false, bool $insideElement = false): string
    {
        $restoreLead = $insideElement && $this->verseLead;
        if ($restoreLead) {
            $this->verseLead = false;
        }
        $out = '';
        if ($this->profile !== null) {
            $out = $this->profileInlines($nodes, $depth, $nested, $this->profile);
            if ($restoreLead) {
                $this->verseLead = true;
            }

            return $out;
        }
        // With no comment in the tree, or a single node, C2-H-069 drops nothing.
        $list = $this->state->comments && count($nodes) > 1 ? self::dropCommentLineBreaks($nodes, $nested) : $nodes;
        foreach ($list as $node) {
            $written = strlen($out);
            $tag = $node->f === [] && !isset($node->layout['snippetCarrier']) ? Tables::DELIMITER_HTML[$node->type] ?? null : null;
            if ($tag !== null) {
                // A delimiter span with no attributes, the common case of node(), without its lookups.
                $out .= '<' . $tag . '>' . $this->inlines($node->children ?? [], $depth + 1, true, true) . '</' . $tag . '>';
            } elseif ($node->type === 'text') {
                $value = $node->f['value'] ?? '';
                // Plain text needs no escaping: the check of Escape::text, done here to save two calls.
                $out .= !$this->verse && is_string($value) && strcspn($value, Escape::TEXT_SPECIAL) === strlen($value)
                    ? $value : $this->textHtml(PlainText::str($value));
            } else {
                $out .= $this->other($node, $depth);
            }
            // A node that writes nothing, such as a comment, leaves the lead of the line in place.
            if ($this->verseLead && strlen($out) > $written) {
                $this->verseLead = false;
            }
        }

        if ($restoreLead) {
            $this->verseLead = true;
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $depth
     * @param bool $nested
     * @param \MarkupCarve\Carve\Html\Profile $profile
     *
     * @return string
     */
    private function profileInlines(array $nodes, int $depth, bool $nested, Profile $profile): string
    {
        $out = '';
        foreach (self::dropCommentLineBreaks($nodes, $nested, $profile) as $node) {
            $written = strlen($out);
            if ($node->type === 'smart_punctuation' && $this->o->quotes !== null && $profile->allowsInline($node)) {
                $out .= Escape::text($this->quote($node, $this->o->quotes));
            } else {
                $out .= $profile->inline($node, $depth, $this);
            }
            if ($this->verseLead && strlen($out) > $written) {
                $this->verseLead = false;
            }
        }

        return $out;
    }

    /**
     * A node that is no plain text and no bare delimiter span.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function other(Node $node, int $depth): string
    {
        if ($node->type === 'smart_punctuation' && $this->o->quotes !== null) {
            return Escape::text($this->quote($node, $this->o->quotes));
        }

        return $this->node($node, $depth);
    }

    /**
     * C2-H-078: a quote that carries the glyph of its kind takes the glyph of a registered extension.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string} $quotes
     *
     * @return string
     */
    private function quote(Node $node, array $quotes): string
    {
        if (!$this->o->smartTypography) {
            return PlainText::str($node->f['source'] ?? '');
        }

        return PlainText::quotedGlyph($node, $quotes);
    }

    /**
     * C2-H-160, C2-H-165: whether a node outside any link writes no text under the profile. Nothing is reported.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    public function writesNothing(Node $node): bool
    {
        $profile = $this->profile;
        if ($profile === null) {
            return false;
        }
        if (!$profile->allowsInline($node)) {
            return $node->type !== 'comment' && $profile->plainInline($node) === '';
        }
        if ($node->type !== 'link' || $this->o->profile !== 'comment') {
            return false;
        }
        $key = $node->f['key'] ?? null;
        $href = $node->f['href'] ?? null;
        if (!is_string($href) || (is_string($key) && !isset($this->state->linkDefs[$key]) && !$profile->allowsBlockType('heading'))) {
            return false;
        }

        return !UrlPolicy::passes($href, $this->o) && $profile->plainInline($node) === '';
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param bool $nested
     * @param \MarkupCarve\Carve\Html\Profile|null $profile
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function dropCommentLineBreaks(array $nodes, bool $nested = false, ?Profile $profile = null): array
    {
        $hasComment = false;
        foreach ($nodes as $n) {
            if ($n->type === 'comment') {
                $hasComment = true;

                break;
            }
        }
        if (!$hasComment) {
            return $nodes;
        }
        $drop = [];
        $count = count($nodes);
        $lineStart = 0;
        for ($i = 0; $i <= $count; $i++) {
            $isBreak = $i < $count && ($nodes[$i]->type === 'soft_break' || $nodes[$i]->type === 'hard_break');
            if ($i < $count && !$isBreak) {
                continue;
            }
            if (self::commentOnly($nodes, $lineStart, $i)) {
                if ($i < $count && ($lineStart > 0 || !$nested) && ($profile === null || $profile->allowsInline($nodes[$i]))) {
                    $drop[$i] = true;
                } elseif (
                    $i === $count && $lineStart > 0 && !$nested
                    && ($profile === null || $profile->allowsInline($nodes[$lineStart - 1]))
                ) {
                    $drop[$lineStart - 1] = true;
                }
            }
            $lineStart = $i + 1;
        }
        $out = [];
        foreach ($nodes as $i => $n) {
            if (!isset($drop[$i])) {
                $out[] = $n;
            }
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $from
     * @param int $to
     *
     * @return bool
     */
    private static function commentOnly(array $nodes, int $from, int $to): bool
    {
        $comment = false;
        for ($i = $from; $i < $to; $i++) {
            $n = $nodes[$i];
            if ($n->type === 'comment') {
                $comment = true;
            } elseif ($n->type !== 'text' || trim(PlainText::str($n->f['value'] ?? ''), " \t") !== '') {
                return false;
            }
        }

        return $comment;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    public function node(Node $node, int $depth = 0): string
    {
        $previous = $this->log->currentNode;
        $this->log->currentNode = $node;
        try {
            $html = $this->nodeContent($node, $depth);

            return $this->o->roundtrip && isset($node->layout['snippetCarrier']) ? self::withCarrier($node, $html) : $html;
        } finally {
            $this->log->currentNode = $previous;
        }
    }

    /**
     * C2-H-215: the carriers of an expanded use on the element of its one copy node, or on a span around a link that
     * writes no `<a>`.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $html
     *
     * @return string
     */
    private static function withCarrier(Node $node, string $html): string
    {
        $text = SnippetExpander::carrierText($node);
        $opens = $node->type === 'link' ? str_starts_with($html, '<a ') || str_starts_with($html, '<a>')
            : str_starts_with($html, '<') && !str_starts_with($html, '</');
        $close = $opens ? strpos($html, '>') : false;
        if ($close === false) {
            return '<span' . $text . '>' . $html . '</span>';
        }
        if ($html[$close - 1] === '/') {
            $close--;
        }

        return substr($html, 0, $close) . $text . substr($html, $close);
    }

    private function textHtml(string $value): string
    {
        return $this->verse ? $this->verseText($value) : Escape::text($value);
    }

    /**
     * C2-H-043: a run of spaces and tabs is one `&nbsp;` per column when it leads the line or covers two or more
     * columns, else one space. Columns count from the start of the text node; a tab goes to the next multiple of 4.
     *
     * @param string $value
     *
     * @return string
     */
    private function verseText(string $value): string
    {
        $len = strlen($value);
        $i = strcspn($value, " \t");
        if ($i === $len) {
            return Escape::text($value);
        }
        $lead = $this->verseLead && $i === 0;
        if (strpos($value, "\t") === false) {
            // Without a tab a run's width is its length: every space beside another space is a no-break space.
            $out = (string)preg_replace('/ (?= )|(?<= ) /', '&nbsp;', Escape::text($value));

            return $lead && $out[0] === ' ' ? '&nbsp;' . substr($out, 1) : $out;
        }
        $out = $i > 0 ? Escape::text(substr($value, 0, $i)) : '';
        // One column per code point; plain ASCII skips the count.
        $multibyte = preg_match('/[\x80-\xFF]/', $value) === 1;
        $col = $multibyte ? $i - (int)preg_match_all('/[\x80-\xBF]/', substr($value, 0, $i)) : $i;
        while ($i < $len) {
            $n = strspn($value, " \t", $i);
            $start = $col;
            for ($end = $i + $n; $i < $end; $i++) {
                $col = $value[$i] === "\t" ? ($col & ~3) + 4 : $col + 1;
            }
            $width = $col - $start;
            $out .= $lead || $width > 1 ? str_repeat('&nbsp;', $width) : ' ';
            $lead = false;
            $n = strcspn($value, " \t", $i);
            if ($n > 0) {
                $part = substr($value, $i, $n);
                $out .= Escape::text($part);
                $col += $multibyte ? $n - (int)preg_match_all('/[\x80-\xBF]/', $part) : $n;
                $i += $n;
            }
        }

        return $out;
    }

    private function fixed(string $type): string
    {
        return $type === 'hard_break' && $this->o->xhtml ? "<br />\n" : self::FIXED[$type];
    }

    private function nodeContent(Node $node, int $depth): string
    {
        $type = $node->type;
        if ($type === 'text') {
            return $this->textHtml(PlainText::str($node->f['value'] ?? ''));
        }
        if (isset(self::FIXED[$type])) {
            return $this->fixed($type);
        }
        if ($type === 'soft_break') {
            return $this->o->softBreak === 'br' && $this->o->xhtml ? "<br />\n" : self::SOFT_BREAKS[$this->o->softBreak];
        }
        $attrs = $node->f['attrs'] ?? null;
        $attrs = $attrs instanceof Attrs ? $attrs : null;
        $lang = $node->f['lang'] ?? null;
        $lang = is_string($lang) ? $lang : null;
        $method = self::METHODS[$type] ?? null;
        if ($method !== null) {
            return $this->$method($node, $attrs, $lang, $depth);
        }
        $kids = $node->children ?? [];
        $tag = Tables::DELIMITER_HTML[$type] ?? null;
        if ($tag !== null) {
            return '<' . $tag . $this->aw->build([], null, AttrWriter::revision($type, $attrs), $lang, dir: AttrWriter::dirOf($node)) . '>'
                . $this->inlines($kids, $depth + 1, true, true) . '</' . $tag . '>';
        }

        return $this->inlines($kids, $depth + 1, true);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs Unused; the uniform signature of METHODS.
     * @param string|null $lang Unused.
     * @param int $depth Unused.
     *
     * @return string
     */
    private function smart(Node $node, ?Attrs $attrs = null, ?string $lang = null, int $depth = 0): string
    {
        $f = $node->f;

        return Escape::text(PlainText::str($this->o->smartTypography ? ($f['glyph'] ?? $f['source'] ?? '') : ($f['source'] ?? '')));
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function code(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        return '<code' . $this->aw->build([], null, $attrs, $lang, dir: AttrWriter::dirOf($node)) . '>'
            . Escape::text(PlainText::str($node->f['value'] ?? '')) . '</code>';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function literal(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        $text = Escape::text(PlainText::str($node->f['value'] ?? ''));

        $dir = AttrWriter::dirOf($node);

        return $attrs === null && $lang === null && $dir === null
            ? $text : '<span' . $this->aw->build([], null, $attrs, $lang, dir: $dir) . '>' . $text . '</span>';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function criticComment(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        $attrs = AttrWriter::revision('critic_comment', $attrs);

        return '<span' . $this->aw->build([], null, $attrs, $lang, ['critic-comment'], dir: AttrWriter::dirOf($node)) . '>'
            . Escape::text(PlainText::str($node->f['value'] ?? '')) . '</span>';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs Unused; the uniform signature of METHODS.
     * @param string|null $lang Unused.
     * @param int $depth Unused.
     *
     * @return string
     */
    private function citationGroup(Node $node, ?Attrs $attrs = null, ?string $lang = null, int $depth = 0): string
    {
        return Escape::text(PlainText::str($node->f['raw'] ?? ''));
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth
     *
     * @return string
     */
    private function smallCaps(Node $node, ?Attrs $attrs, ?string $lang, int $depth): string
    {
        return '<span' . $this->aw->build([], null, $attrs, $lang, ['smallcaps'], dir: AttrWriter::dirOf($node)) . '>'
            . $this->inlines($node->children ?? [], $depth + 1, true, true) . '</span>';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth
     *
     * @return string
     */
    private function noteMarkOf(Node $node, ?Attrs $attrs, ?string $lang, int $depth): string
    {
        return $this->noteMark($node, $depth);
    }

    /**
     * C2-H-072, C2-H-168.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function math(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        $value = PlainText::str($node->f['value'] ?? '');
        $display = ($node->f['display'] ?? false) === true;
        $classes = ['math', $display ? 'display' : 'inline'];
        $out = '<span' . $this->aw->build([], null, $attrs, $lang, $classes, [], [['role', 'math']], dir: AttrWriter::dirOf($node)) . '>'
            . ($display ? '\\[' : '\\(') . Escape::text($value) . ($display ? '\\]' : '\\)') . '</span>';
        // C2-H-151: a numbered equation of a supplied tree.
        $number = $node->f['number'] ?? null;
        $prefix = $node->f['numberPrefix'] ?? null;
        if ($display && is_int($number) && is_string($prefix)) {
            $out .= ' <span class="equation-number">' . Escape::text($prefix . ' ' . $number) . '</span>';
        }

        return $out;
    }

    /**
     * C2-H-051, C2-H-053, C2-H-054.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs Unused; the uniform signature of METHODS.
     * @param string|null $lang Unused.
     * @param int $depth Unused.
     *
     * @return string
     */
    private function rawInline(Node $node, ?Attrs $attrs = null, ?string $lang = null, int $depth = 0): string
    {
        $value = PlainText::str($node->f['value'] ?? '');
        $format = PlainText::str($node->f['format'] ?? '');
        if ($format !== 'html') {
            $this->log->loss('raw-format-dropped', 'warning', ['kind' => 'inline', 'format' => $format, 'target' => 'HTML']);

            return '';
        }
        if ($this->o->rawHtml) {
            return $value;
        }
        $this->log->escapedRaw = true;
        if ($this->o->roundtrip) {
            return '<span data-carve-raw="' . Escape::attr($format) . '">' . Escape::text($value) . '</span>';
        }

        return Escape::text($value);
    }

    /**
     * C2-H-075, C2-H-099, C2-H-175: `abbr`, `time` and `kbd` keys, and those a registered extension adds, nest from inside
     * out.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth
     *
     * @return string
     */
    private function span(Node $node, ?Attrs $attrs, ?string $lang, int $depth): string
    {
        $layers = [];
        $rest = $attrs;
        if ($attrs !== null) {
            $rest = clone $attrs;
            foreach ($this->o->semanticKeys as [$key, $target]) {
                $value = null;
                foreach ($rest->pairs as [$name, $candidate]) {
                    if ($name === $key) {
                        $value = $candidate;

                        break;
                    }
                }
                if ($value !== null) {
                    $rest->remove($key);
                    $layers[] = [$key, $target, $value];
                }
            }
        }
        $citation = self::quoteCitation($layers);
        $isAbbr = false;
        foreach ($layers as [$key]) {
            $isAbbr = $isAbbr || $key === 'abbr';
        }
        $this->abbrSpan += $isAbbr ? 1 : 0;
        $inner = $this->inlines($node->children ?? [], $depth + 1, true, true);
        $this->abbrSpan -= $isAbbr ? 1 : 0;
        if ($layers === []) {
            return '<span' . $this->aw->build([], null, $attrs, $lang, dir: AttrWriter::dirOf($node)) . '>' . $inner . '</span>';
        }
        $last = count($layers) - 1;
        foreach ($layers as $i => [$key, $target, $value]) {
            $structural = $this->semanticStructural($key, $target, $value, $citation, $i === $last, $rest);
            $attr = $i === $last
                ? $this->aw->build($structural, null, $rest, $lang, dir: AttrWriter::dirOf($node))
                : AttrWriter::join($structural, $this->o->xhtml);
            $inner = '<' . $key . $attr . '>' . $inner . '</' . $key . '>';
        }

        return $inner;
    }

    /**
     * A valued cite beside q supplies the quote's attribute instead of an inner element (C2-X-066).
     *
     * @param list<array{0: string, 1: string|null, 2: string}> $layers
     */
    private static function quoteCitation(array &$layers): ?string
    {
        if ($layers === [] || $layers[count($layers) - 1][0] !== 'q') {
            return null;
        }
        foreach ($layers as $at => [$key, , $value]) {
            if ($key === 'cite' && $value !== '') {
                array_splice($layers, $at, 1);

                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<array{0: string, 1: string}>
     */
    private function semanticStructural(string $key, ?string $target, string $value, ?string $citation, bool $outer, ?Attrs $rest): array
    {
        if ($key === 'q' && $citation !== null) {
            return [['cite', $this->aw->filterValue('cite', $citation)]];
        }
        if ($target === null || $value === '' || ($outer && $rest?->get($target) !== null)) {
            return [];
        }

        return [[$target, $this->aw->filterValue($target, $value)]];
    }

    /**
     * C2-H-079, C2-H-081, C2-H-085, C2-H-088, C2-H-141.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth
     *
     * @return string
     */
    private function link(Node $node, ?Attrs $attrs, ?string $lang, int $depth): string
    {
        $unresolved = $this->unresolvedOrFrozenLink($node, $attrs, $lang, $depth);
        if ($unresolved !== null) {
            return $unresolved;
        }
        $key = $node->f['key'] ?? null;
        $href = $node->f['href'] ?? null;
        // C2-H-177: a reference to a degraded heading writes as unresolved, without changing resolution.
        if (
            is_string($key) && $this->profile !== null && !isset($this->state->linkDefs[$key])
            && !$this->profile->allowsBlockType('heading')
        ) {
            return $this->unresolved($node, $attrs, $lang, $depth);
        }
        if ($this->linkDepth > 0) {
            return $this->inlines($node->children ?? [], $depth + 1, true);
        }
        $def = is_string($key) ? $this->state->linkDefs[$key] ?? null : null;
        $lang = self::definitionLanguage($lang, $def, $attrs);
        if ($this->o->profile === 'comment' && !UrlPolicy::passes(PlainText::str($href), $this->o)) {
            $this->destination(PlainText::str($href));

            return $this->profile?->plainInline($node) ?? Escape::text(PlainText::of($node->children ?? []));
        }
        $merged = self::mergeDefinition($attrs, $def);
        $structural = $this->linkStructural($node, is_string($key) ? $key : null, PlainText::str($href), $def, $merged);
        $this->linkDepth++;
        $saved = $this->moved;
        $this->moved = '';
        $outerSnippet = $this->linkSnippet;
        $this->linkSnippet = SnippetExpander::mark($node);
        $inner = $this->inlines($node->children ?? [], $depth + 1, true, true);
        $this->linkSnippet = $outerSnippet;
        $moved = $this->moved;
        $this->moved = $saved;
        $this->linkDepth--;

        $attributes = $this->aw->build($structural, null, $merged, $lang, dir: AttrWriter::dirOf($node), element: 'a');

        return '<a' . $attributes . '>' . $inner . '</a>' . $moved;
    }

    /**
     * C2-H-177: a transformed heading use retains its authored spelling when the profile omits headings.
     */
    private function unresolvedOrFrozenLink(Node $node, ?Attrs $attrs, ?string $lang, int $depth): ?string
    {
        $key = $node->f['key'] ?? null;
        if (is_string($key) && !is_string($node->f['href'] ?? null)) {
            return $this->unresolved($node, $attrs, $lang, $depth);
        }

        return $this->frozenUnresolvedLink($node, $attrs, $lang, $depth);
    }

    private function frozenUnresolvedLink(Node $node, ?Attrs $attrs, ?string $lang, int $depth): ?string
    {
        if ($this->profile === null || $this->profile->allowsBlockType('heading')) {
            return null;
        }
        $data = $node->f['data'] ?? null;
        if (!is_array($data)) {
            return null;
        }
        foreach ($data as $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($value, 'heading-xref' . "\0")) {
                return Escape::text('</#' . substr($value, 13) . '>');
            }
            if (str_starts_with($value, 'heading-reference' . "\0")) {
                $source = clone $node;
                $source->f['key'] = substr($value, 19);
                $source->f['refForm'] = match ($value[18] ?? '') {
                    'c' => 'collapsed', 's' => 'shortcut', default => 'full',
                };

                return $this->unresolved($source, $attrs, $lang, $depth);
            }
        }

        return null;
    }

    /**
     * C2-H-010: `href`, `title` and `rel` of a link, then the roundtrip carriers of a reference.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string|null $key
     * @param string $href
     * @param \MarkupCarve\Carve\Node|null $def
     * @param \MarkupCarve\Carve\Attrs|null $merged Loses an authored `rel`, which becomes structural.
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private function linkStructural(Node $node, ?string $key, string $href, ?Node $def, ?Attrs &$merged): array
    {
        $structural = [['href', $this->destination($href)]];
        $tooltip = $def === null ? $node->f['tooltip'] ?? null : $def->f['tooltip'] ?? null;
        if (is_string($tooltip)) {
            $structural[] = ['title', $tooltip];
        }
        $rel = $this->rel($merged);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        if ($this->o->roundtrip && $key !== null) {
            $structural = array_merge($structural, $this->refCarriers($node, $key, $def));
        }

        return $structural;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param string $key
     * @param \MarkupCarve\Carve\Node|null $def
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private function refCarriers(Node $node, string $key, ?Node $def): array
    {
        $out = [['data-carve-ref', $key]];
        $form = $node->f['refForm'] ?? null;
        if ($form === 'collapsed') {
            $out[] = ['data-carve-ref-collapsed', null];
        } elseif ($form === 'shortcut') {
            $out[] = ['data-carve-ref-shortcut', null];
        }
        // C2-H-224: what the definition merged in, so an import can give it back to the definition.
        $given = $def === null ? '' : $this->definitionText[spl_object_id($def)] ??= self::definitionText($def);
        if ($given !== '') {
            $out[] = ['data-carve-ref-attrs', $given];
        }

        return $out;
    }

    private static function definitionText(Node $def): string
    {
        $attrs = $def->f['attrs'] ?? null;
        $lang = $def->f['lang'] ?? null;

        return self::attributeText($attrs instanceof Attrs ? $attrs : null, is_string($lang) ? $lang : null);
    }

    /**
     * C2-H-141: the classes of the definition first, the reference's id and keys win.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param \MarkupCarve\Carve\Node|null $def
     *
     * @return \MarkupCarve\Carve\Attrs|null
     */
    private static function mergeDefinition(?Attrs $attrs, ?Node $def): ?Attrs
    {
        $defAttrs = $def?->f['attrs'] ?? null;
        if (!$defAttrs instanceof Attrs) {
            return $attrs;
        }
        $merged = clone $defAttrs;
        if ($attrs !== null) {
            // A key of the reference replaces the definition's and takes the reference's place (oracle order).
            foreach ($attrs->pairs as [$key]) {
                $merged->remove($key);
            }
            $merged->merge($attrs);
        }

        return $merged;
    }

    private static function definitionLanguage(?string $lang, ?Node $def, ?Attrs $referenceAttrs): ?string
    {
        if ($lang !== null) {
            return $lang;
        }
        foreach ($referenceAttrs->pairs ?? [] as [$key]) {
            if (strcasecmp($key, 'lang') === 0) {
                return null;
            }
        }
        $defined = $def?->f['lang'] ?? null;

        return is_string($defined) ? $defined : null;
    }

    /**
     * C2-H-167: the authored words, then the profile's words not among them.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return string|null
     */
    private function rel(?Attrs &$attrs): ?string
    {
        $words = [];
        $authored = $attrs?->get('rel');
        if ($authored !== null) {
            $attrs = clone $attrs;
            $attrs->remove('rel');
            $authored = $this->aw->filterValue('rel', $authored);
            // C2-H-167: one character class run, linear; a rel value is a few words.
            $words = preg_split('/[ \t\n\f\r]+/', $authored, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        foreach ($this->profile?->linkRel() ?? [] as $word) {
            if (!in_array($word, $words, true)) {
                $words[] = $word;
            }
        }

        return $words === [] ? null : implode(' ', $words);
    }

    /**
     * C2-H-082, C2-H-160: a denied destination is written empty and reported.
     *
     * @param string $url
     * @param \MarkupCarve\Carve\Node|null $owner The image node when its paragraph renders it directly.
     * @param string|null $field The destination field of that direct image.
     *
     * @return string
     */
    public function destination(string $url, ?Node $owner = null, ?string $field = null): string
    {
        if (UrlPolicy::passes($url, $this->o)) {
            return $url;
        }
        $reportedNode = $owner ?? $this->log->currentNode;
        $field ??= isset($reportedNode?->f['src']) ? 'src' : (isset($reportedNode?->f['href']) ? 'href' : null);
        $this->log->loss(
            'destination-denied',
            'error',
            variant: $field === 'src' ? 1 : 0,
            node: $owner,
            field: $field,
        );

        return '';
    }

    /**
     * C2-H-085, C2-H-139: brackets and label as text, the attribute block behind it.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth
     *
     * @return string
     */
    private function unresolved(Node $node, ?Attrs $attrs, ?string $lang, int $depth): string
    {
        $key = PlainText::str($node->f['key'] ?? '');
        if ($node->type === 'image') {
            $out = '![' . Escape::text(PlainText::str($node->f['alt'] ?? '')) . ']';
        } else {
            $out = '[' . $this->inlines($node->children ?? [], $depth + 1, true, true) . ']';
        }
        $form = $node->f['refForm'] ?? null;
        if ($form === 'full') {
            $out .= '[' . Escape::text($key) . ']';
        } elseif ($form === 'collapsed') {
            $out .= '[]';
        }

        return $out . Escape::text(self::attributeText($attrs, $lang));
    }

    /**
     * C2-H-139: id, classes, language, keys.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     *
     * @return string
     */
    public static function attributeText(?Attrs $attrs, ?string $lang): string
    {
        $parts = [];
        if ($attrs?->id !== null) {
            $parts[] = '#' . $attrs->id;
        }
        foreach ($attrs !== null ? $attrs->classes : [] as $class) {
            $parts[] = '.' . $class;
        }
        if ($lang !== null) {
            $parts[] = ':' . $lang;
        }
        foreach ($attrs !== null ? $attrs->pairs : [] as [$k, $v]) {
            // C2-H-139: one anchored negated class, linear; roundtrip text only, not per node.
            $parts[] = $v === '' ? $k : $k . '=' . (preg_match('/^[^\s"\'\\\\|}]+$/', $v) === 1 ? $v : '"' . addcslashes($v, '"\\') . '"');
        }

        return $parts === [] ? '' : '{' . implode(' ', $parts) . '}';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function autolink(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        $href = PlainText::str($node->f['href'] ?? '');
        $text = Escape::text(PlainText::str($node->f['text'] ?? $href));
        if ($this->linkDepth > 0) {
            return $text;
        }
        if ($this->o->profile === 'comment' && !UrlPolicy::passes($href, $this->o)) {
            $this->destination($href);

            return $text;
        }
        $structural = [['href', $this->destination($href)]];
        $rel = $this->rel($attrs);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        if ($this->o->roundtrip) {
            $structural[] = ['data-carve-autolink', null];
        }

        $attributes = $this->aw->build($structural, null, $attrs, $lang, dir: AttrWriter::dirOf($node), element: 'a');

        return '<a' . $attributes . '>' . $text . '</a>';
    }

    /**
     * C2-H-080, C2-H-160: an authored `src` is never written.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     * @param int|null $sourceLine C2-H-016: a block image is the paragraph's element.
     *
     * @return string
     */
    public function image(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0, ?int $sourceLine = null): string
    {
        $key = $node->f['key'] ?? null;
        $src = $node->f['src'] ?? null;
        if (is_string($key) && !is_string($src)) {
            return $this->unresolved($node, $attrs, $lang, 0);
        }
        $def = is_string($key) ? $this->state->linkDefs[$key] ?? null : null;
        $lang = self::definitionLanguage($lang, $def, $attrs);
        $merged = self::mergeDefinition($attrs, $def);
        $tooltip = $def === null ? $node->f['tooltip'] ?? null : $def->f['tooltip'] ?? null;
        $structural = [['src', $this->destination(PlainText::str($src), $node, 'src')]];
        // C2-H-080: an image whose alt text is unknown writes no alt.
        if (isset($node->f['alt']) || ($node->f['decorative'] ?? null) === true) {
            $structural[] = ['alt', PlainText::str($node->f['alt'] ?? '')];
        }
        if (is_string($tooltip)) {
            $structural[] = ['title', $tooltip];
        }
        if ($this->o->roundtrip && is_string($key)) {
            $structural = array_merge($structural, $this->refCarriers($node, $key, $def));
        }

        $attributes = $this->aw->build(
            $structural,
            null,
            $merged,
            $lang,
            sourceLine: $sourceLine,
            dir: AttrWriter::dirOf($node),
            element: 'img',
        );

        return '<img' . $attributes . ($this->o->xhtml ? ' />' : '>');
    }

    /**
     * C2-H-086, C2-H-088.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function noteMark(Node $node, int $depth): string
    {
        $number = $node->f['number'] ?? null;
        $id = $this->state->refIds[spl_object_id($node)] ?? null;
        if (!is_int($number) || $id === null) {
            return $this->unresolvedNoteMark($node, $depth);
        }
        $structural = [['id', $id], ['href', '#' . $this->state->noteIds[$number]], ['role', 'doc-noteref']];
        if ($this->o->roundtrip && $node->type === 'footnote_ref') {
            $structural[] = ['data-carve-footnote-label', PlainText::str($node->f['key'] ?? '')];
        }
        // C2-H-215: a mark that moves out of the copy of a use behind a link outside it names that use.
        $use = $this->o->roundtrip && $this->linkDepth > 0 ? SnippetExpander::mark($node) : null;
        if ($use !== null && $use !== $this->linkSnippet) {
            $structural[] = ['data-carve-snippet-mark', (string)$use];
        }
        $attrs = $node->f['attrs'] ?? null;
        $attributes = $this->aw->build($structural, '', $attrs instanceof Attrs ? $attrs : null, element: 'a');
        $mark = '<a' . $attributes . '><sup>' . $number . '</sup></a>';
        if ($this->linkDepth > 0) {
            $this->moved .= $mark;

            return '';
        }

        return $mark;
    }

    private function unresolvedNoteMark(Node $node, int $depth): string
    {
        if ($node->type === 'inline_footnote') {
            return $this->inlines($node->children ?? [], $depth + 1, true);
        }
        $attrs = $node->f['attrs'] ?? null;
        $lang = $node->f['lang'] ?? null;
        $text = '[^' . PlainText::str($node->f['key'] ?? '') . ']';

        return Escape::text($text . self::attributeText(
            $attrs instanceof Attrs ? $attrs : null,
            is_string($lang) ? $lang : null,
        ));
    }

    /**
     * C2-H-096, C2-H-097.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function xref(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        $key = PlainText::str($node->f['key'] ?? '');
        $href = $node->f['href'] ?? null;
        if (!is_string($href)) {
            return Escape::text('</#' . $key . '>');
        }
        $display = $this->o->xrefDisplay ? PlainText::str($node->f['display'] ?? '') : '';
        $text = $this->state->xrefHtmlText($key, $display) ?? Escape::text($key);
        if (!$this->derivedFits(strlen($text))) {
            $text = Escape::text($key);
        }
        if ($this->linkDepth > 0) {
            return $text;
        }
        $structural = [['href', $this->destination($href)]];
        if ($this->o->roundtrip) {
            $structural[] = ['data-carve-xref', null];
        }

        $attributes = $this->aw->build($structural, null, $attrs, $lang, dir: AttrWriter::dirOf($node), element: 'a');

        return '<a' . $attributes . '>' . $text . '</a>';
    }

    /**
     * C2-H-098, C2-H-099.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function abbreviation(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        $term = Escape::text(PlainText::str($node->f['key'] ?? ''));
        $expansion = $node->f['expansion'] ?? null;
        if ($this->abbrSpan > 0 || !is_string($expansion) || !$this->derivedFits(strlen($expansion))) {
            return $term;
        }

        return '<abbr' . $this->aw->build([['title', $expansion]], null, $attrs, $lang, dir: AttrWriter::dirOf($node)) . '>'
            . $term . '</abbr>';
    }

    private function derivedFits(int $cost): bool
    {
        if ($cost <= $this->state->derivedRemaining) {
            $this->state->derivedRemaining -= $cost;

            return true;
        }
        if (!$this->state->budgetReported) {
            $this->state->budgetReported = true;
            $this->log->loss('derived-text-budget', 'warning', ['budget' => $this->state->derivedBudget]);
        }

        return false;
    }

    /**
     * C2-H-100, C2-H-126: inert spans, or anchors when `social` gives a URL.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function social(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        $mention = $node->type === 'mention';
        $name = PlainText::str($mention ? $node->f['target'] ?? '' : $node->f['name'] ?? '');
        $label = $mention && is_string($node->f['label'] ?? null) ? $node->f['label'] : ($mention ? '@' : '#') . $name;
        $inner = '<strong>' . Escape::text($label) . '</strong>';
        $url = $this->linkDepth > 0 || ($this->profile !== null && !$this->profile->allowsType('link'))
            ? null : Social::url($this->o, $mention, $name);
        $class = $mention ? 'mention' : 'tag';
        if ($url === null) {
            return '<span' . $this->aw->build([], null, $attrs, $lang, [$class], dir: AttrWriter::dirOf($node)) . '>' . $inner . '</span>';
        }

        $rel = $this->rel($attrs);
        $structural = [['href', $this->destination($url)]];
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        $built = $this->aw->build($structural, null, $attrs, $lang, [$class], dir: AttrWriter::dirOf($node), element: 'a');
        // C2-H-011: on a mention or a tag the class stands first.
        // C2-H-011: one negated class between fixed text, linear; once per linked mention or tag.
        if (preg_match('/ class="[^"]*"/', $built, $m) === 1) {
            $built = $m[0] . str_replace($m[0], '', $built);
        }

        return '<a' . $built . '>' . Escape::text($label) . '</a>';
    }

    /**
     * C2-H-101.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth Unused; the uniform signature of METHODS.
     *
     * @return string
     */
    private function symbol(Node $node, ?Attrs $attrs, ?string $lang, int $depth = 0): string
    {
        $name = PlainText::str($node->f['name'] ?? '');
        $out = $this->o->symbols[$name] ?? Escape::text(':' . $name . ':');
        if ($attrs === null && $lang === null) {
            return $out;
        }

        return '<span' . $this->aw->build([], null, $attrs, $lang, dir: AttrWriter::dirOf($node)) . '>' . $out . '</span>';
    }

    /**
     * C2-H-066, C2-H-067.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs Unused; the uniform signature of METHODS.
     * @param string|null $lang Unused.
     * @param int $depth Unused.
     *
     * @return string
     */
    private function captionNumber(Node $node, ?Attrs $attrs = null, ?string $lang = null, int $depth = 0): string
    {
        $n = $node->f['n'] ?? null;
        $text = is_int($n) ? (string)$n : '#';
        if ($this->o->roundtrip && is_int($n)) {
            return '<span data-carve-caption-number' . ($this->o->xhtml ? '=""' : '') . '>' . $text . '</span>';
        }

        return $text;
    }

    /**
     * C2-H-076, C2-X-034: a qualified inline extension uses its registered renderer or its fallback.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth
     *
     * @return string
     */
    private function extension(Node $node, ?Attrs $attrs, ?string $lang, int $depth): string
    {
        $name = PlainText::str($node->f['name'] ?? '');
        if (str_contains($name, '.')) {
            $renderer = $this->o->rendered[Walk::key($node)] ?? null;
            if ($renderer !== null) {
                try {
                    /** @var mixed $html */
                    $html = $renderer($node, ($this->host)());
                    if (!is_string($html)) {
                        throw new UnexpectedValueException('renderer returned a value that is not a string');
                    }

                    return $html;
                } catch (Throwable $error) {
                    $this->log->rendererFailed($node, $error);
                }
            } else {
                $this->log->loss('extension-fallback-rendered', 'warning', ['name' => $name]);
            }
            $fallback = $node->f['fallback'] ?? null;
            $wrapped = $attrs !== null && (!$attrs->isEmpty() || $lang !== null || isset($node->f['dir']));
            $content = $this->inlines(PlainText::nodes(is_array($fallback) ? $fallback : $node->children), $depth + 1, true, $wrapped);
            if ($attrs === null || $attrs->isEmpty() && $lang === null && !isset($node->f['dir'])) {
                return $content;
            }

            return '<span' . $this->aw->build([], null, $attrs, $lang, dir: AttrWriter::dirOf($node)) . '>'
                . $content . '</span>';
        }

        return '<span' . $this->aw->build([], null, $attrs, $lang, ['ext-' . $name], dir: AttrWriter::dirOf($node)) . '>'
            . $this->inlines($node->children ?? [], $depth + 1, true, true) . '</span>';
    }

    /**
     * C2-H-142.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     * @param int $depth
     *
     * @return string
     */
    private function ruby(Node $node, ?Attrs $attrs, ?string $lang, int $depth): string
    {
        $out = '';
        foreach (PlainText::nodes($node->f['pairs'] ?? []) as $pair) {
            $out .= $this->inlines(PlainText::nodes($pair->f['base'] ?? []), $depth + 1, true, true)
                . '<rp>(</rp><rt>'
                . $this->inlines(PlainText::nodes($pair->f['annotation'] ?? []), $depth + 1, true, true)
                . '</rt><rp>)</rp>';
        }

        return '<ruby' . $this->aw->build([], null, $attrs, $lang, dir: AttrWriter::dirOf($node)) . '>' . $out . '</ruby>';
    }
}

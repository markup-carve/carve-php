<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Heading;
use Djot\Node\ContentNodeInterface;
use Djot\Node\Inline\Delete;
use Djot\Node\Inline\Emphasis;
use Djot\Node\Inline\FootnoteRef;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\Highlight;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Insert;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Span;
use Djot\Node\Inline\Strong;
use Djot\Node\Inline\Subscript;
use Djot\Node\Inline\Superscript;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use Djot\Parser\InlineParser;
use Djot\Parser\Utility\AttributeParser;
use MarkupCarve\Carve\Inline\Scanner;
use WeakMap;

/**
 * The library inline parser with djot.js 0.3.2 autolinks (the reference library decides Djot syntax in the 0.2 hub):
 * `<`, content without `<`, `>` or white space, `>`; an email when the content matches `[^:]@`, else a URL when it
 * matches `[a-zA-Z]:`, else no autolink.
 *
 * The library keeps some fast paths to its own class (`$this::class === self::class`), so steps that need them run on a
 * plain library instance.
 *
 * @internal
 */
final class DjotInlineParser extends InlineParser
{
    /**
     * Plain double quote opener positions; forced openers have a separate Djot stack.
     *
     * @var \WeakMap<\Djot\Node\Node, array<int>>
     */
    private WeakMap $plainDoubleOpeners;

    /**
     * @var int Where attributes may start again: djot.js reparses the lines of a refused block attribute run without them.
     */
    private int $attributeFreeEnd = 0;

    private int $attributeFreeLines = 0;

    /**
     * @var \WeakMap<\Djot\Node\Node, array<string>> The id of each inline attribute set read in a container, applied
     *   or not; djot.js reserves it for heading ids either way (carve#7053).
     */
    public WeakMap $attributeIds;

    /**
     * @var \WeakMap<\Djot\Node\Inline\Link|\Djot\Node\Inline\Image, string> Authored suffix of empty-key references.
     */
    public WeakMap $emptyReferenceSources;

    private DjotReferenceText $referenceText;

    /**
     * @var string
     */
    private const WORD_GROUP = '{.a}';

    /**
     * @var array{string, string, int}|null The payload read in place of `WORD_GROUP`, its text and where it ends.
     */
    private ?array $wordGroup = null;

    public function __construct(BlockParser $blockParser)
    {
        parent::__construct($blockParser);
        $this->attributeIds = new WeakMap();
        $this->emptyReferenceSources = new WeakMap();
        $this->plainDoubleOpeners = new WeakMap();
        $this->referenceText = new DjotReferenceText();
    }

    /**
     * The next paragraph begins with the given number of lines of a refused block attribute run.
     */
    public function withoutAttributesInLines(int $lines): void
    {
        $this->attributeFreeLines = $lines;
    }

    public function parse(
        Node $parent,
        string $text,
        int $sourceLine = 0,
        ?array $sourceLineMap = null,
        ?int $sourceColumn = null,
        bool $endsLine = true,
    ): void {
        $this->plainDoubleOpeners = new WeakMap();
        $text = DjotAttributeLines::untagText($text);
        $this->scansSpans = str_contains($text, '[^') || strpbrk($text, '"\'') !== false;
        $this->attributeFreeEnd = $this->attributeFreeLines > 0 ? $this->refusedRunEnd($text) : 0;
        $this->attributeFreeLines = 0;
        $this->parsedText = $text;
        $this->pairedQuotes = null;
        $this->keyDepth = $parent instanceof Heading ? 1 : 0;
        parent::parse($parent, $text, $sourceLine, $sourceLineMap, $sourceColumn, $endsLine);
        if ($parent instanceof Heading) {
            $this->referenceText->keep($parent, $text);
        }
    }

    private string $parsedText = '';

    /**
     * @var array<int, true>|null The offsets of the delimiters djot.js pairs in the parsed text.
     */
    private ?array $pairedQuotes = null;

    private bool $recordsQuotes = false;

    /**
     * @var int Above 0 inside content whose text is a reference key.
     */
    private int $keyDepth = 0;

    /**
     * The text of a heading's implicit reference.
     */
    public function headingKey(Heading $heading): string
    {
        return $this->referenceText->kept($heading);
    }

    protected function resolveAbbreviationSegments(Node $parent): void
    {
        // This joins the quote nodes with the text around them.
        if ($parent instanceof Heading) {
            $this->referenceText->keep($parent, $this->parsedText);
        }
        parent::resolveAbbreviationSegments($parent);
    }

    private function recordPair(int $open, int $close): void
    {
        if ($this->recordsQuotes) {
            $this->pairedQuotes[$open] = true;
            $this->pairedQuotes[$close] = true;
        }
    }

    private function pairsQuote(int $offset): bool
    {
        if ($this->pairedQuotes === null) {
            $outer = [$this->bracketScanText, $this->bracketScanEnds, $this->bracketScanLabelEnds, $this->delimiterScanEnds];
            $this->bracketScanText = null;
            $this->scanText($this->parsedText);
            [$this->bracketScanText, $this->bracketScanEnds, $this->bracketScanLabelEnds, $this->delimiterScanEnds] = $outer;
        }

        return isset($this->pairedQuotes[$offset]);
    }

    private function refusedRunEnd(string $text): int
    {
        $end = -1;
        for ($line = 0; $line < $this->attributeFreeLines && $end !== false; $line++) {
            $end = strpos($text, "\n", $end + 1);
        }

        return $end === false ? strlen($text) : $end;
    }

    protected function applyConsecutiveAttributes(Node $node, string $text, int $startPos): int
    {
        $group = $text === self::WORD_GROUP ? $this->takeWordGroup() : null;
        if ($group !== null) {
            [$payload, $text, $startPos] = $group;
            $node->removeAttribute('class');
            $this->applyAttributesToNode($node, $payload);
        }
        if ($this->textOrigin + $startPos < $this->attributeFreeEnd) {
            return $startPos;
        }

        return parent::applyConsecutiveAttributes($node, $text, $startPos);
    }

    /**
     * djot.js reads each `{...}` group on its own and then merges it into the target: a group's class is appended
     * to the classes of earlier groups, every other key replaces.
     */
    protected function applyAttributesToNode(Node $node, string $attrStr): void
    {
        $group = new Span();
        parent::applyAttributesToNode($group, DjotAttributeOpener::spellIds($attrStr));
        foreach ($group->getAttributes() as $key => $value) {
            $earlier = $key === 'class' ? (string)$node->getAttribute('class') : '';
            $node->setAttribute(self::attributeKey($key), $earlier !== '' ? $earlier . ' ' . $value : $value);
        }
    }

    /**
     * PHP turns a decimal array key into an int, which the library's typed methods reject and its merges renumber. A
     * leading space keeps it a string, and HTML reads the same name.
     */
    public static function attributeKey(string|int $key): string
    {
        return is_int($key) ? ' ' . $key : $key;
    }

    protected function emitSmartQuote(Node $parent, string &$buffer, string $text, int $pos, string $quote, ?bool $forced = null): void
    {
        if ($quote === '"') {
            if ($forced === null) {
                $openers = $this->plainDoubleOpeners[$parent] ?? [];
                $last = end($openers);
                if ($last !== false && $last !== $pos - 1) {
                    array_pop($openers);
                    $forced = false;
                } else {
                    $openers[] = $pos;
                    $forced = true;
                }
                $this->plainDoubleOpeners[$parent] = $openers;
            }
        }
        parent::emitSmartQuote($parent, $buffer, $text, $pos, $quote, $forced);
        if ($this->keyDepth > 0) {
            $children = $parent->getChildren();
            $this->referenceText->set($children[array_key_last($children)], $this->pairsQuote($this->textOrigin + $pos) ? '' : $quote);
        }
    }

    /**
     * @var string The white space of JavaScript `\s` beyond ASCII, which the djot.js autolink pattern also excludes.
     */
    private const UNICODE_SPACE = '/[\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]/u';

    /**
     * @var string The characters djot.js matches as emphasis or quote delimiters.
     */
    private const DELIMITERS = '_*^~+=-"\'';

    /**
     * @var string Where the bracket scan stops: brackets, escapes, verbatim, autolinks, `{` and delimiters.
     */
    private const BRACKET_SCAN_STOPS = '[]\\`<{_*^~+=-"\'';

    /**
     * @var array<string, class-string<\Djot\Node\Node>> The node of each braced span marker.
     */
    private const BRACED_NODES = [
        '=' => Highlight::class,
        '+' => Insert::class,
        '-' => Delete::class,
        '~' => Subscript::class,
        '^' => Superscript::class,
        '_' => Emphasis::class,
        '*' => Strong::class,
    ];

    private ?InlineParser $library = null;

    private bool $scansSpans = false;

    /**
     * The unmatched single-backtick code node has no Carve code spelling. Preserve its delimiter as text.
     *
     * @return array{node: \Djot\Node\Inline\Code|\Djot\Node\Inline\RawInline|\Djot\Node\Inline\Text, pos: int}|null
     */
    protected function parseCodeSpan(string $text, int $pos): ?array
    {
        $width = strspn($text, '`', $pos);
        $after = $pos + $width;
        if ($width === 1 && $after + strspn($text, ' ', $after) === strlen($text)) {
            return ['node' => new Text(substr($text, $pos)), 'pos' => strlen($text)];
        }

        return parent::parseCodeSpan($text, $pos);
    }

    private ?string $bracketScanText = null;

    /**
     * @var array<int, int|null>
     */
    private array $bracketScanEnds = [];

    /**
     * @var array<int, int> The `]` that closes the reference label of the link text opened at each key.
     */
    private array $bracketScanLabelEnds = [];

    /**
     * @var array<int, int> The `X` or `X}` that closes the opener `X` or `{X` at each key, from the scan of the whole text.
     */
    private array $delimiterScanEnds = [];

    protected function parseInlines(Node $parent, string $text, int $origin = 0): void
    {
        $outerText = $this->bracketScanText;
        $outerEnds = $this->bracketScanEnds;
        $outerLabelEnds = $this->bracketScanLabelEnds;
        $outerDelimiterEnds = $this->delimiterScanEnds;
        try {
            if ($this->imageDepth > 0 && !$this->flattening && $this->inlineDepth >= self::MAX_INLINE_DEPTH) {
                $this->parseFlattened($parent, $text, $origin);

                return;
            }
            parent::parseInlines($parent, $text, $origin);
        } finally {
            $this->bracketScanText = $outerText;
            $this->bracketScanEnds = $outerEnds;
            $this->bracketScanLabelEnds = $outerLabelEnds;
            $this->delimiterScanEnds = $outerDelimiterEnds;
        }
    }

    /**
     * djot.js starts a new attribute target at an escape and requires each attribute to have a marker or value.
     * The library otherwise folds an escaped punctuation into the word before it and accepts boolean bare words.
     *
     * @return array{textBuffer: string, pos: int}|null
     */
    protected function parseInlineAttributes(string $text, int $pos, string $textBuffer, Node $parent): ?array
    {
        if ($this->textOrigin + $pos < $this->attributeFreeEnd) {
            return null;
        }
        $first = $text[$pos + 1] ?? '';
        $simple = $first === '.' || $first === '#';
        if ($simple) {
            $end = strpos($text, '}', $pos + 2);
            $simple = $end !== false && strcspn($text, " \t\n\r\f", $pos + 1, $end - $pos - 1) === $end - $pos - 1;
        }
        if (!$simple) {
            $end = $this->findAttributeEnd($text, $pos);
            if ($end !== null && !$this->djotAttributes(DjotAttributeOpener::spellIds(substr($text, $pos + 1, $end - $pos - 1)))) {
                return null;
            }
        }
        if ($pos >= 2 && $text[$pos - 2] === '\\' && ctype_punct($text[$pos - 1])) {
            $this->attributeWordBoundary = max($this->attributeWordBoundary, count($parent->getChildren()) - 1);
        }
        $read = $this->hasOddKeys($text, $pos)
            ? $this->readOddKeys($text, $pos, $textBuffer, $parent)
            : parent::parseInlineAttributes($text, $pos, $textBuffer, $parent);
        $end = $read === null ? null : $this->findAttributeEnd($text, $pos);
        if ($end !== null) {
            $group = DjotAttributeOpener::spellIds(trim(substr($text, $pos + 1, $end - $pos - 1)));
            $id = AttributeParser::parse($this->removeAttributeComments($group))['id'] ?? null;
            if (is_string($id) && $id !== '') {
                $ids = $this->attributeIds[$parent] ?? [];
                $ids[] = $id;
                $this->attributeIds[$parent] = $ids;
            }
        }

        return $read;
    }

    private function hasOddKeys(string $text, int $pos): bool
    {
        if (preg_match('/\G\{(?:\s*([0-9:])|[^{}]*#[\w:-]*+[^\s}\w:-])/', $text, $match, 0, $pos) !== 1) {
            return false;
        }
        $end = isset($match[1]) ? null : $this->findAttributeEnd($text, $pos);
        $group = $end === null ? '' : substr($text, $pos + 1, $end - $pos - 1);

        return isset($match[1]) || DjotAttributeOpener::spellIds($group) !== $group;
    }

    /**
     * The library reads a group behind a word only when its first key starts with a letter and its ids are ASCII, so
     * it reads `WORD_GROUP` in its place and the word then takes the group itself.
     *
     * @return array{textBuffer: string, pos: int}|null
     */
    private function readOddKeys(string $text, int $pos, string $textBuffer, Node $parent): ?array
    {
        $end = $this->findAttributeEnd($text, $pos);
        $payload = $end === null ? '' : substr($text, $pos + 1, $end - $pos - 1);
        if ($end === null || !$this->isValidAttrPayload($payload)) {
            return null;
        }
        $this->wordGroup = [$payload, $text, $end + 1];
        $boundaryEnd = $this->attributeWordBoundaryEnd;
        $this->attributeWordBoundaryEnd = $boundaryEnd === $pos ? 0 : -1;
        $read = parent::parseInlineAttributes(self::WORD_GROUP, 0, $textBuffer, $parent);
        $this->attributeWordBoundaryEnd = $boundaryEnd;
        if ($this->takeWordGroup() !== null && $read !== null) {
            $read['pos'] = $end + 1;
        }

        return $read;
    }

    /**
     * @return array{string, string, int}|null
     */
    private function takeWordGroup(): ?array
    {
        $group = $this->wordGroup;
        $this->wordGroup = null;

        return $group;
    }

    protected function findAttributeEnd(string $text, int $pos): ?int
    {
        // Not the library's scan, which would drop the ends it found in the text around the group.
        if ($text === self::WORD_GROUP && $pos === 0) {
            return strlen($text) - 1;
        }

        return DjotAttributeOpener::quotedIdEnd($text, $pos) ?? parent::findAttributeEnd($text, $pos);
    }

    protected function isValidAttrPayload(string $attrStr): bool
    {
        // djot.js reads `{_` and `{-` as braced markers.
        if (str_starts_with($attrStr, '_') || str_starts_with($attrStr, '-')) {
            return false;
        }
        $attrStr = DjotAttributeOpener::spellIds($attrStr);

        return $this->djotAttributes($attrStr) && parent::isValidAttrPayload($attrStr);
    }

    private function djotAttributes(string $payload): bool
    {
        // The common single specifier already has the reference grammar's required marker or equals sign.
        if (
            $payload !== '' && strcspn($payload, " \t\n\r\f") === strlen($payload)
            && (str_starts_with($payload, '.') || str_starts_with($payload, '#') || str_contains($payload, '='))
        ) {
            return true;
        }
        $payload = $this->removeAttributeComments($payload);
        $quoted = '(?:"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\')';
        $token = '(?:[.#][A-Za-z0-9_:-]+|[A-Za-z0-9_:-]+=(?:' . $quoted . '|[A-Za-z0-9_:-]+))';

        return preg_match('/^\s*(?:' . $token . '(?:\s+' . $token . ')*)?\s*$/D', $payload) === 1;
    }

    private int $imageDepth = 0;

    /**
     * @var string What the alt text read last adds to a reference key.
     */
    private string $altKey = '';

    protected function parseImage(string $text, int $pos): ?array
    {
        // djot.js reads `[^label]` as a footnote reference before an image can open on it, so `!` stays text.
        if (self::noteRefEnd($text, $pos + 1) !== null) {
            return null;
        }
        $this->imageDepth++;
        try {
            $result = parent::parseImage($text, $pos);
            if ($result !== null && $this->keyDepth > 0) {
                $this->referenceText->set($result['node'], $this->altKey);
            }
            if (
                $result !== null && $this->blockParser instanceof DjotBlockParser
                && $this->blockParser->referenceKey($result['node']) === ''
            ) {
                $end = $this->findBalancedBracketEnd($text, $pos + 1);
                $labelEnd = $this->bracketScanLabelEnds[$pos + 1] ?? null;
                if ($end !== null && $labelEnd !== null && $result['pos'] === $labelEnd + 1) {
                    $this->emptyReferenceSources[$result['node']] = substr($text, $end, $result['pos'] - $end);
                }
            }

            return $result;
        } finally {
            $this->imageDepth--;
        }
    }

    protected function parseFootnoteRef(string $text, int $pos): ?array
    {
        $result = self::noteRefEnd($text, $pos) === null ? null : parent::parseFootnoteRef($text, $pos);
        if ($result !== null) {
            // The library drops the attributes of a reference (carve#7561).
            $result['pos'] = $this->applyConsecutiveAttributes($result['node'], $text, $result['pos']);
        }

        return $result;
    }

    /**
     * Where the footnote reference at `$at` ends. An unescaped `[` before the first `]` makes the label invalid, so
     * the opener stays a plain bracket, as in djot.js (carve#7256).
     */
    private static function noteRefEnd(string $text, int $at): ?int
    {
        if (preg_match('/\G\[\^[^\]]+\]/', $text, $match, 0, $at) !== 1) {
            return null;
        }
        $slashes = 0;
        $end = $at + strlen($match[0]) - 1;
        for ($i = $at + 2; $i < $end; $i++) {
            if ($text[$i] === '\\') {
                $slashes++;

                continue;
            }
            if ($text[$i] === '[' && $slashes % 2 === 0) {
                return null;
            }
            $slashes = 0;
        }

        return $end + 1;
    }

    private bool $flattening = false;

    /**
     * Inside an image label only the alt reads the inlines, so past the library's depth guard, which keeps the rest as
     * literal source, the label loses its link and image brackets in one pass and its other inlines are read once more.
     */
    private function parseFlattened(Node $parent, string $text, int $origin): void
    {
        $depth = $this->inlineDepth;
        $this->flattening = true;
        $this->inlineDepth = 0;
        try {
            parent::parseInlines($parent, self::withoutLabelBrackets($text), $origin);
        } finally {
            $this->inlineDepth = $depth;
            $this->flattening = false;
        }
    }

    private static function withoutLabelBrackets(string $text): string
    {
        $out = [];
        $openers = [];
        $length = strlen($text);
        $at = 0;
        while ($at < $length) {
            $char = $text[$at];
            if ($char === '\\' && $at + 1 < $length) {
                $out[] = substr($text, $at, 2);
                $at += 2;
            } elseif ($char === '`') {
                $end = self::codeSpanEnd($text, $at);
                $out[] = substr($text, $at, $end - $at);
                $at = $end;
            } elseif ($char === '[' || ($char === '!' && ($text[$at + 1] ?? '') === '[')) {
                $openers[] = count($out);
                $out[] = $char === '!' ? '![' : '[';
                $at += strlen($out[array_key_last($out)]);
            } else {
                $end = $char === ']' && $openers !== [] ? self::labelCloserEnd($text, $at + 1) : null;
                if ($end !== null) {
                    $out[array_pop($openers)] = '';
                    $at = $end;
                } else {
                    $out[] = $char;
                    $at++;
                }
            }
        }

        return implode('', $out);
    }

    /**
     * Where the code span opened by the backtick run at `$at` ends, or the end of the run when no run of its length
     * closes it.
     */
    private static function codeSpanEnd(string $text, int $at): int
    {
        $run = strspn($text, '`', $at);
        $from = $at + $run;
        while (($next = strpos($text, '`', $from)) !== false) {
            $length = strspn($text, '`', $next);
            if ($length === $run) {
                return $next + $length;
            }
            $from = $next + $length;
        }

        return $at + $run;
    }

    /**
     * Where the destination, reference or attributes after a label's `]` end, or null when none follows.
     */
    private static function labelCloserEnd(string $text, int $at): ?int
    {
        $closers = ['(' => ')', '[' => ']', '{' => '}'];
        $close = $closers[$text[$at] ?? ''] ?? null;
        if ($close === null) {
            return null;
        }
        $end = strpos($text, $close, $at + 1);

        return $end === false ? null : $end + 1;
    }

    /**
     * The library link with the brackets of `findBalancedBracketEnd()`: a reference label ends where djot.js ends it,
     * and `]{` before a brace delimiter closes a span, as in djot.js. A brace that starts an attribute block the
     * library refuses leaves the brackets text (djot.js 00eb258).
     *
     * @return array{node: \Djot\Node\Inline\InlineNode, pos: int}|array{unclosed_link: true, link_text: string, continue_pos: int}|null
     */
    protected function parseLink(string $text, int $pos): ?array
    {
        $end = $this->findBalancedBracketEnd($text, $pos);
        $next = $end === null ? '' : ($text[$end + 1] ?? '');
        if ($end !== null && $next === '[') {
            $labelEnd = $this->bracketScanLabelEnds[$pos] ?? null;
            if ($labelEnd !== null) {
                return $this->referenceLink($text, $pos, $end, $labelEnd);
            }
        }
        $result = parent::parseLink($text, $pos);
        if (isset($result['node']) && $result['node'] instanceof Link && $end !== null && $next === '(') {
            $this->restoreEscapedDestinationSpaces($result['node'], $text, $end + 1);
        }
        if ($result === null && $end !== null && $next === '{' && strpbrk($text[$end + 2] ?? ' ', '_*~^+=\'"-') !== false) {
            $span = new Span();
            $this->parseInlines($span, substr($text, $pos + 1, $end - $pos - 1), $this->textOrigin + $pos + 1);

            return ['node' => $span, 'pos' => $end + 1];
        }

        return $result;
    }

    /**
     * The Djot library retains an escaped space's backslash in a destination. Read the source spelling here, while
     * one escaped backslash followed by a space is still distinguishable from a backslash escaping that space.
     */
    private function restoreEscapedDestinationSpaces(Link $link, string $text, int $open): void
    {
        $end = $this->findLinkDestinationEnd($text, $open);
        if ($end === null) {
            return;
        }
        $raw = substr($text, $open + 1, $end - $open - 2);
        if (!str_contains($raw, '\\ ')) {
            return;
        }
        $raw = preg_replace('/(?:\r\n|\r|\n)[ \t]*/', '', $raw) ?? $raw;
        $raw = preg_replace_callback(
            '/(\\\\+) /',
            static fn (array $match): string => substr($match[1], 0, strlen($match[1]) - strlen($match[1]) % 2) . ' ',
            $raw,
        ) ?? $raw;
        $url = preg_replace('/\\\\([!"#$%&\'()*+,\-.\/:;<=>?@\[\\\\\]\^_`{|}~])/', '$1', $raw) ?? $raw;
        $previous = $link->getDestination();
        if (
            $this->blockParser instanceof DjotBlockParser && $previous !== null
            && str_starts_with($previous, '#') && str_starts_with($url, '#')
        ) {
            $this->blockParser->correctLastAnchorLink(substr($previous, 1), substr($url, 1));
        }
        $link->setDestination($url);
    }

    /**
     * A reference link as djot.js reads it: the label ends at `$labelEnd`, and an empty label takes the text content
     * of the link (`getStringContent`). Both are trimmed with their white space runs collapsed.
     *
     * @return array{node: \Djot\Node\Inline\Link, pos: int}
     */
    private function referenceLink(string $text, int $pos, int $end, int $labelEnd): array
    {
        $linkText = substr($text, $pos + 1, $end - $pos - 1);
        $label = substr($text, $end + 2, $labelEnd - $end - 2);
        $link = new Link();
        $this->keyDepth += $label === '' ? 1 : 0;
        $this->parseInlines($link, $linkText, $this->textOrigin + $pos + 1);
        $this->keyDepth -= $label === '' ? 1 : 0;
        $ref = $label === '' ? $this->referenceText->of($link, $linkText, !str_contains($linkText, '][')) : self::unescapeLabel($label);
        $ref = trim(preg_replace('/[ \t\r\n]+/', ' ', $ref) ?? '', " \t\r\n");
        $link->setReferenceLabel($label === '' ? '' : $ref);
        $location = $this->warningLocation($pos, substr($text, $pos, $labelEnd - $pos + 1));
        $endPos = $this->applyConsecutiveAttributes($link, $text, $labelEnd + 1);
        if ($ref === '' && $endPos === $labelEnd + 1) {
            $this->emptyReferenceSources[$link] = substr($text, $end, $endPos - $end);
        }
        if ($this->blockParser->defersReferences()) {
            $this->blockParser->deferReference($link, $ref, $location['line'], $location['column']);

            return ['node' => $link, 'pos' => $endPos];
        }
        $definition = $this->blockParser->getReference($ref);
        if ($definition === null) {
            $this->blockParser->addUndefinedReferenceWarning($ref, $location['line'], $location['column'], true);

            return ['node' => $link, 'pos' => $endPos];
        }
        $this->blockParser->markReferenceUsed($ref, $this->currentLine);
        $link->setDestination($definition->url);
        foreach ($definition->attributes as $key => $value) {
            if ($key === 'class') {
                $link->addClass((string)$value);
            } elseif ($link->getAttribute($key) === null) {
                $link->setAttribute($key, (string)$value);
            }
        }

        return ['node' => $link, 'pos' => $endPos];
    }

    /**
     * djot.js matches an explicit label by its text, so a backslash escape counts as the character it escapes.
     */
    private static function unescapeLabel(string $label): string
    {
        if (!str_contains($label, '\\')) {
            return $label;
        }

        return preg_replace('/\\\\([!-\/:-@\[-`{-~ ])/', '$1', $label) ?? $label;
    }

    /**
     * The `]` that closes the `[` at `$open`, found the way djot.js matches openers: a `]` closes the last open `[`
     * only when `(`, `[` or `{` follows it, any other `]` is text (carve#6665), and a closing emphasis or quote drops
     * the openers inside it. After `][` the link text closes only once its label does: the label's `[` is no opener,
     * and the next `]` that finds the link text as the last open `[` closes the label, whatever follows it.
     *
     * One scan from the start of the text decides every `[` in it, so openers before `$open` take part as in djot.js.
     * A `[` that scan does not see as an opener gets a scan of its own.
     */
    protected function findBalancedBracketEnd(string $text, int $open): ?int
    {
        $this->scanText($text);
        if (array_key_exists($open, $this->bracketScanEnds)) {
            return $this->bracketScanEnds[$open];
        }

        return $this->scanBrackets($text, $open);
    }

    private function scanText(string $text): void
    {
        if ($text !== $this->bracketScanText) {
            $this->bracketScanText = $text;
            $this->bracketScanEnds = [];
            $this->bracketScanLabelEnds = [];
            $this->delimiterScanEnds = [];
            $this->recordsQuotes = $this->pairedQuotes === null && $text === $this->parsedText;
            $this->pairedQuotes = $this->recordsQuotes ? [] : $this->pairedQuotes;
            $this->scanBrackets($text, null);
            $this->recordsQuotes = false;
        }
    }

    /**
     * The library closes `{X` at the first `X}` after it, so a span nested in one of its kind ended the outer span
     * (carve-php#6489). djot.js closes it where its opener scan does, and an opener the scan dropped stays text.
     *
     * @return array{node: \Djot\Node\Node, pos: int}|null
     */
    protected function parseBracedInline(string $text, int $pos): ?array
    {
        $nodeClass = self::BRACED_NODES[$text[$pos + 1] ?? ''] ?? null;
        if ($nodeClass === null) {
            return parent::parseBracedInline($text, $pos);
        }
        $this->scanText($text);
        $close = $this->delimiterScanEnds[$pos] ?? null;
        if ($close === null) {
            return null;
        }

        return $this->scannedSpan($text, $pos, $close, 2, new $nodeClass());
    }

    /**
     * The library closes a span at a delimiter inside a footnote reference (`x^2[^1]`), and keeps a span that a quote
     * pair closes around (`'a _b' c_`).
     *
     * @param string $text
     * @param int $pos
     * @param string $delimiter
     * @param class-string<\Djot\Node\Node> $nodeClass
     *
     * @return array{node: \Djot\Node\Node, pos: int}|null
     */
    protected function parseDelimited(string $text, int $pos, string $delimiter, string $nodeClass): ?array
    {
        if (!$this->scansSpans) {
            return parent::parseDelimited($text, $pos, $delimiter, $nodeClass);
        }
        $this->scanText($text);
        $close = $this->delimiterScanEnds[$pos] ?? null;

        return $close === null ? null : $this->scannedSpan($text, $pos, $close, 1, new $nodeClass());
    }

    /**
     * @return array{node: \Djot\Node\Node, pos: int}
     */
    private function scannedSpan(string $text, int $pos, int $close, int $width, Node $node): array
    {
        $start = $pos + $width;
        $this->parseInlines($node, substr($text, $start, $close - $start), $this->textOrigin + $start);
        $end = $close + $width;
        if (($text[$end] ?? '') === '{' && !isset(self::BRACED_NODES[$text[$end + 1] ?? ''])) {
            $end = $this->applyConsecutiveAttributes($node, $text, $end);
        }

        return ['node' => $node, 'pos' => $end];
    }

    /**
     * @param string $text
     * @param int|null $own The `[` the scan starts at, or null to scan the whole text.
     *
     * @return int|null The `]` that closes `$own`.
     */
    private function scanBrackets(string $text, ?int $own): ?int
    {
        /** @var array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers kind, start, end and label `]` of each open opener */
        $openers = [];
        /** @var array<string, array<int, int>> $byKind the index in `$openers` of each open opener, by kind */
        $byKind = ['[' => []];
        if ($own !== null) {
            self::pushOpener($openers, $byKind, '[', $own, $own);
        }
        $length = strlen($text);
        $at = $own === null ? 0 : $own + 1;
        while ($at < $length) {
            $at += strcspn($text, self::BRACKET_SCAN_STOPS, $at);
            if ($at >= $length) {
                break;
            }
            $skipped = $this->skippedEnd($text, $at);
            if ($skipped !== null) {
                $at = $skipped;

                continue;
            }
            $char = $text[$at];
            if ($char === '[') {
                self::pushOpener($openers, $byKind, '[', $at, $at);
                $at++;

                continue;
            }
            if ($char === ']') {
                $resume = $this->closeBracket($text, $at, $openers, $byKind, $own);
                if ($resume === null) {
                    return $this->bracketScanEnds[(int)$own];
                }
                $at = $resume;

                continue;
            }
            $at = $this->matchDelimiter($text, $at, $openers, $byKind, $own === null);
        }
        $this->dropOpeners($openers, $byKind, 0);

        return null;
    }

    /**
     * Where an escape, a verbatim span, an autolink or a footnote reference at `$at` ends; null when none starts there.
     */
    private function skippedEnd(string $text, int $at): ?int
    {
        $next = $text[$at + 1] ?? '';

        return match ($text[$at]) {
            '\\' => $next === '' ? null : $at + 2,
            '`' => $this->findVerbatimEnd($text, $at),
            '<' => $this->findAutolinkEnd($text, $at),
            '[' => $next === '^' ? self::noteRefEnd($text, $at) : null,
            default => null,
        };
    }

    /**
     * @param string $text
     * @param int $at
     * @param array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers
     * @param array<string, array<int, int>> $byKind
     * @param int|null $own
     *
     * @return int|null Where the scan goes on, or null once the scan's own `[` has closed.
     */
    private function closeBracket(string $text, int $at, array &$openers, array &$byKind, ?int $own): ?int
    {
        if ($byKind['['] === []) {
            return $at + 1;
        }
        $index = (int)end($byKind['[']);
        $start = $openers[$index][1];
        if (isset($openers[$index][3])) {
            $this->bracketScanEnds[$start] = $openers[$index][3];
            $this->bracketScanLabelEnds[$start] = $at;
            if ($start === $own) {
                return null;
            }
            $this->dropOpeners($openers, $byKind, $index);

            return $at + 1;
        }
        $next = $text[$at + 1] ?? '';
        if ($next === '[') {
            $this->dropOpeners($openers, $byKind, $index + 1);
            $opener = $openers[$index];
            $opener[3] = $at;
            $openers[$index] = $opener;
            $this->bracketScanEnds[$at + 1] ??= null;

            return $at + 2;
        }
        if ($next !== '(' && $next !== '{') {
            return $at + 1;
        }
        $this->bracketScanEnds[$start] = $at;
        if ($start === $own) {
            return null;
        }
        $this->dropOpeners($openers, $byKind, $index);
        if ($next === '(') {
            return $this->findLinkDestinationEnd($text, $at + 1) ?? $at + 1;
        }
        $attributeEnd = $this->findAttributeEnd($text, $at + 1);
        if ($attributeEnd !== null && $this->isValidAttrPayload(substr($text, $at + 2, $attributeEnd - $at - 2))) {
            return $attributeEnd + 1;
        }

        return $at + 1;
    }

    /**
     * djot.js `betweenMatched`: a closer matches the last opener of its kind and drops every opener after it.
     *
     * @param string $text
     * @param int $at
     * @param array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers
     * @param array<string, array<int, int>> $byKind
     * @param bool $whole Whether the scan reads the whole text, so its closers are the ones djot.js matches.
     */
    private function matchDelimiter(string $text, int $at, array &$openers, array &$byKind, bool $whole): int
    {
        $char = $text[$at];
        $next = $text[$at + 1] ?? '';
        if ($char === '{') {
            if ($next !== '' && str_contains(self::DELIMITERS, $next)) {
                self::pushOpener($openers, $byKind, '{' . $next, $at, $at + 1);

                return $at + 2;
            }

            return $at + 1;
        }
        $braced = $next === '}';
        $before = $at > 0 ? $text[$at - 1] : ' ';
        if ($braced || !ctype_space($before)) {
            $kind = $braced ? '{' . $char : $char;
            $index = ($byKind[$kind] ?? []) === [] ? null : end($byKind[$kind]);
            if ($index !== null && $openers[$index][2] !== $at - 1) {
                if ($whole) {
                    $this->delimiterScanEnds[$openers[$index][1]] = $at;
                    $this->recordPair($openers[$index][2], $at);
                }
                $this->dropOpeners($openers, $byKind, $index);

                return $at + ($braced ? 2 : 1);
            }
        }
        if ($braced || $next === '' || ctype_space($next) || str_contains('+=-', $char)) {
            return $at + ($braced ? 2 : 1);
        }
        if ($char === "'" && $at > 0 && !str_contains(" \t\r\n\"'-([", $before)) {
            return $at + 1;
        }
        self::pushOpener($openers, $byKind, $char, $at, $at);

        return $at + 1;
    }

    /**
     * @param array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers
     * @param array<string, array<int, int>> $byKind
     * @param int $end
     * @param int $start
     * @param string $kind
     */
    private static function pushOpener(array &$openers, array &$byKind, string $kind, int $start, int $end): void
    {
        $byKind[$kind][] = count($openers);
        $openers[] = [$kind, $start, $end];
    }

    /**
     * Drops the opener at `$index` and every opener after it, as djot.js `clearOpeners` does; a dropped `[` closes
     * nowhere.
     *
     * @param array<int, array{0: string, 1: int, 2: int, 3?: int}> $openers
     * @param array<string, array<int, int>> $byKind
     * @param int $index
     */
    private function dropOpeners(array &$openers, array &$byKind, int $index): void
    {
        for ($last = count($openers) - 1; $last >= $index; $last--) {
            [$kind, $start] = $openers[$last];
            if ($kind === '[' && !array_key_exists($start, $this->bracketScanEnds)) {
                $this->bracketScanEnds[$start] = null;
            }
            array_pop($byKind[$kind]);
            array_pop($openers);
        }
    }

    /**
     * @return array{node: \Djot\Node\Inline\Link, pos: int}|null
     */
    protected function parseAutolink(string $text, int $pos): ?array
    {
        $autolink = $this->autolink($text, $pos);
        if ($autolink === null) {
            return null;
        }
        [$content, $email, $endPos] = $autolink;
        // carve#7213: djot.js#162 prefixes `mailto:` to an address that already has a scheme.
        $scheme = $email && preg_match('/\A[A-Za-z][A-Za-z0-9+.-]*:/', $content) === 1;
        $link = new Link(($email && !$scheme ? 'mailto:' : '') . $content);
        $link->setAutolink(true);
        if ($scheme && Scanner::isUrl($content)) {
            $link->setAttribute('data-carve-autolink', '');
        }
        $link->appendChild(new Text($content));
        if ($endPos < strlen($text) && $text[$endPos] === '{') {
            $endPos = $this->applyConsecutiveAttributes($link, $text, $endPos);
        }

        return ['node' => $link, 'pos' => $endPos];
    }

    /**
     * Past 8,192 bytes of abbreviation keys only the library class switches to its matcher; a subclass loses every
     * abbreviation to a regex PCRE refuses.
     *
     * @param \Djot\Node\Node $parent
     * @param string $text
     * @param array<string, string> $abbreviations
     */
    protected function flushTextWithAbbreviations(Node $parent, string $text, array $abbreviations): void
    {
        $this->library ??= new InlineParser($this->blockParser);
        $this->library->flushTextWithAbbreviations($parent, $text, $abbreviations);
    }

    /**
     * An image's alt as djot.js `getStringContent` gives it: the text of every leaf that has one, a line break as `\n`.
     */
    protected function extractText(Node $node): string
    {
        if ($this->keyDepth > 0) {
            $this->altKey = $this->referenceText->of($node, $this->parsedText, false);
        }

        return self::altText($node);
    }

    private static function altText(Node $node): string
    {
        $text = '';
        foreach ($node->getChildren() as $child) {
            $text .= match (true) {
                $child instanceof ContentNodeInterface => $child->getContent(),
                $child instanceof FootnoteRef => $child->getLabel(),
                $child instanceof Image => $child->getAlt(),
                $child instanceof SoftBreak, $child instanceof HardBreak => "\n",
                default => self::altText($child),
            };
        }

        return $text;
    }

    protected function findAutolinkEnd(string $text, int $pos): ?int
    {
        return $this->autolink($text, $pos)[2] ?? null;
    }

    /**
     * @return array{0: string, 1: bool, 2: int}|null The content, whether it is an email, and the offset after `>`.
     */
    private function autolink(string $text, int $pos): ?array
    {
        if (($text[$pos] ?? '') !== '<') {
            return null;
        }
        $length = strcspn($text, "<> \t\n\v\f\r", $pos + 1);
        if ($length === 0 || ($text[$pos + 1 + $length] ?? '') !== '>') {
            return null;
        }
        $content = substr($text, $pos + 1, $length);
        if (preg_match(self::UNICODE_SPACE, $content) === 1) {
            return null;
        }
        $email = preg_match('/[^:]@/', $content) === 1;
        if (!$email && preg_match('/[a-zA-Z]:/', $content) !== 1) {
            return null;
        }

        return [$content, $email, $pos + $length + 2];
    }
}

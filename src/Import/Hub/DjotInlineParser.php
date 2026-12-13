<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Heading;
use Djot\Node\Inline\Code;
use Djot\Node\Inline\Delete;
use Djot\Node\Inline\Emphasis;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Inline\Highlight;
use Djot\Node\Inline\Insert;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\RawInline;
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
    use DjotInlineLinks;
    use DjotInlineScan;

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

    private ?int $attributeFreeOffset = null;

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
    public function withoutAttributesInLines(int $lines, ?int $firstLineEnd = null): void
    {
        $this->attributeFreeLines = $lines;
        $this->attributeFreeOffset = $firstLineEnd;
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
        $this->attributeFreeOffset = null;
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

    public function imageAltKey(Heading $heading): string
    {
        return $this->referenceText->of($heading, $this->parsedText, false, true);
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
        if ($this->attributeFreeOffset !== null) {
            return min($this->attributeFreeOffset, strlen($text));
        }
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
        $quotedValueBrace = $quote === '"' && $forced === false && $this->textOrigin + $pos < $this->attributeFreeEnd
            && ($text[$pos - 1] ?? '') === '=' && ($text[$pos + 1] ?? '') === '}' && ($text[$pos + 2] ?? '') === '"';
        if ($quotedValueBrace) {
            $forced = null;
        }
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
        if ($quotedValueBrace) {
            $buffer .= '}';
        }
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

        $parsed = parent::parseCodeSpan($text, $pos);
        if ($parsed === null || !$parsed['node'] instanceof Code) {
            return $parsed;
        }
        $code = $parsed['node'];
        $content = $code->getContent();
        $normalized = self::joinCodeBoundaryLines($content);
        if ($normalized !== $content) {
            $code->setContent($normalized);
        }
        $closed = substr($text, $parsed['pos'] - $width, $width) === str_repeat('`', $width);
        $after = $parsed['pos'];
        if (!$closed) {
            return $parsed;
        }
        $format = '/\G\{=([^{}`_' . DjotHtmlRenderer::JS_SPACE . ']+)\}/u';
        if (preg_match($format, $text, $match, 0, $after) !== 1) {
            return $parsed;
        }

        return [
            'node' => new RawInline($parsed['node']->getContent(), $match[1]),
            'pos' => $after + strlen($match[0]),
        ];
    }

    private static function joinCodeBoundaryLines(string $content): string
    {
        // Djot's block scanner consumes the break beside an interrupting star or table row, even inside verbatim text.
        $marker = '(?:\*{3,}|\|[^\r\n]*\|)';
        $joined = preg_replace('/([^\r\n])\r?\n(' . $marker . ')(?=\r?\n|$)/u', '$1 $2', $content) ?? $content;

        return preg_replace('/\A(\r?\n)(' . $marker . ')\r?\n/u', '$1$2 ', $joined) ?? $joined;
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

    /**
     * The source position of the text currently indexed by delimiterScanEnds.
     */
    private int $scanOrigin = 0;

    /**
     * The offset of a nested substring in the indexed text.
     */
    private int $scanOffset = 0;

    protected function parseInlines(Node $parent, string $text, int $origin = 0): void
    {
        $outerText = $this->bracketScanText;
        $outerEnds = $this->bracketScanEnds;
        $outerLabelEnds = $this->bracketScanLabelEnds;
        $outerDelimiterEnds = $this->delimiterScanEnds;
        $outerScanOrigin = $this->scanOrigin;
        $outerScanOffset = $this->scanOffset;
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
            $this->scanOrigin = $outerScanOrigin;
            $this->scanOffset = $outerScanOffset;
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
        $wordBoundary = $this->attributeWordBoundary;
        $read = $this->hasOddKeys($text, $pos)
            ? $this->readOddKeys($text, $pos, $textBuffer, $parent)
            : parent::parseInlineAttributes($text, $pos, $textBuffer, $parent);
        if ($read !== null) {
            $this->rescueEscapedBraceWord($parent, $text, $pos);
            $before = substr($this->parsedText, 0, $this->textOrigin + $pos);
            $open = strrpos($before, '[');
            $close = strrpos($before, '](');
            $future = substr($this->parsedText, $this->textOrigin + $pos);
            $nextOpen = strpos($future, '[');
            $nextClose = strpos($future, '](');
            $futureLink = $open !== false && ($close === false || $open > $close)
                && $nextClose !== false && ($nextOpen === false || $nextClose < $nextOpen);
            $boundary = str_contains(substr($text, 0, $pos), '{}') ? $wordBoundary : 0;
            (new DjotWordRun($parent, $futureLink, $boundary))->repair();
        }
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

    private function rescueEscapedBraceWord(Node $parent, string $text, int $pos): void
    {
        $children = $parent->getChildren();
        $last = count($children) - 1;
        if ($last < 0 || $children[$last] instanceof Span || !str_starts_with(substr($text, $pos), '{.')) {
            return;
        }
        $word = '';
        $first = $last;
        for ($index = $last; $index >= 0; $index--) {
            $part = $children[$index];
            if (!$part instanceof Text && !$part instanceof EscapedText) {
                break;
            }
            $word = $part->getContent() . $word;
            if (preg_match('/\s/u', $part->getContent())) {
                return;
            }
            if ($part instanceof EscapedText && $part->getContent() === '{') {
                $first = $index;

                break;
            }
        }
        if (!$children[$first] instanceof EscapedText || !str_ends_with($word, '}')) {
            return;
        }
        $end = $this->findAttributeEnd($text, $pos);
        if ($end === null) {
            return;
        }
        for ($index = $last; $index >= $first; $index--) {
            $parent->removeChildAt($index);
        }
        $span = new Span();
        $span->appendChild(new Text($word));
        $this->applyAttributesToNode($span, substr($text, $pos + 1, $end - $pos - 1));
        $parent->appendChild($span);
    }

    protected function attributeWordStart(string $text): int
    {
        $at = strlen($text);
        if (preg_match('/[\p{L}\p{N}]\}$/u', $text) === 1) {
            return parent::attributeWordStart($text);
        }
        while ($at > 0) {
            $char = $text[$at - 1];
            if (
                ctype_space($char) || $this->unicodeSpaceEndingAt($text, $at)
                || str_contains("\"'[`>|]", $char)
            ) {
                break;
            }
            if ($char === '{' && !preg_match('/^[a-zA-Z.#% ]/', substr($text, $at))) {
                break;
            }
            if ($char === '}' && !str_contains(substr($text, 0, $at - 1), '{')) {
                break;
            }
            $at--;
        }

        return $at;
    }

    private function unicodeSpaceEndingAt(string $text, int $at): bool
    {
        if (ord($text[$at - 1]) < 128) {
            return false;
        }
        $start = $at - 1;
        while ($start > 0 && (ord($text[$start]) & 0xC0) === 0x80) {
            $start--;
        }

        return preg_match('/^\s$/u', substr($text, $start, $at - $start)) === 1;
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
            $offset = $this->textOrigin - $this->scanOrigin;
            if (
                $this->bracketScanText !== null && $offset >= 0
                && $offset + strlen($text) <= strlen($this->bracketScanText)
                && !str_contains($this->bracketScanText, '[') && !str_contains($this->bracketScanText, ']')
                && substr_compare($this->bracketScanText, $text, $offset, strlen($text)) === 0
            ) {
                $this->scanOffset = $offset;

                return;
            }
            $this->scanOrigin = $this->textOrigin;
            $this->scanOffset = 0;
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
        $close = $this->delimiterScanEnds[$pos + $this->scanOffset] ?? null;
        if ($close === null || $close - $this->scanOffset >= strlen($text)) {
            // A refused deletion opener is text. The library's failed-attribute path treats
            // its hyphen as a key and swallows later punctuation that Djot parses normally.
            $runEnd = $pos + 2 + strspn($text, '-', $pos + 2);

            return $text[$pos + 1] === '-' && ($text[$pos + 2] ?? '') === '-' && ($text[$runEnd] ?? '') !== '}'
                ? ['node' => new Text('{-'), 'pos' => $pos + 2]
                : null;
        }

        return $this->scannedSpan($text, $pos, $close - $this->scanOffset, 2, new $nodeClass());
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
        $close = $this->delimiterScanEnds[$pos + $this->scanOffset] ?? null;

        return $close === null || $close - $this->scanOffset >= strlen($text)
            ? null : $this->scannedSpan($text, $pos, $close - $this->scanOffset, 1, new $nodeClass());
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
            $this->altKey = $this->referenceText->of($node, $this->altSource, false);
        }

        return $this->referenceText->of($node, $this->altSource, true, true);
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

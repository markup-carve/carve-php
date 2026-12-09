<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * A standalone SVG sanitizer, the port of carve-js `sanitizeSvg` (extensions/blocks/svg-sanitize.ts).
 *
 * A tokenizer, not a regex scrub: an element off the allowlist is dropped with its subtree, an attribute off the
 * allowlist and every `on*` handler is dropped, URL and style values are checked, and only the survivors are written
 * again. The output holds no `<script>`, `<foreignObject>`, `<style>`, event handler, dangerous or external URL, or
 * active CSS. Output bytes equal carve-js on the same input, except for the fixes of carve#6755,
 * carve#6760 and carve#6761.
 */
final class SvgSanitizer
{
    use SvgSanitizerScan;

    /**
     * @var string
     */
    private const SVG_NS = 'http://www.w3.org/2000/svg';

    /**
     * @var string
     */
    private const XLINK_NS = 'http://www.w3.org/1999/xlink';

    /**
     * The only prefixed names written, each exactly in this spelling: prefixes are case-sensitive and the root binds
     * `xlink` when needed (carve#6782, carve#6783).
     *
     * @var array<string, true>
     */
    private const PREFIXED_NAMES = ['xlink:href' => true, 'xmlns:xlink' => true, 'xml:space' => true];

    /**
     * A namespace name that is empty or holds XML whitespace or U+00A0 once its references are read is no URI
     * reference libxml2 accepts (carve#6779, carve#6783, carve#6811).
     *
     * @var string
     */
    private const UNWRITABLE_NAMESPACE = '~^\z|[ \t\n\r\x{A0}]~u';

    /**
     * JavaScript's `\s` and `String.prototype.trim()` set; `\s` in PCRE is ASCII only.
     *
     * @var string
     */
    private const WS = '[' . self::WS_CHARS . ']';

    /**
     * @var string
     */
    private const WS_CHARS = '\t\n\x0B\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    /**
     * Raw characters outside the XML 1.0 `Char` production (carve#6764); valid UTF-8 holds no surrogates.
     *
     * @var string
     */
    private const NON_XML_CHAR = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u';

    /**
     * The single-byte part of `NON_XML_CHAR`.
     *
     * @var string
     */
    private const NON_XML_BYTES = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0B\x0C\x0E\x0F"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F";

    /**
     * Removed before a scheme is read; a probe class, so it is wider than what a target may emit.
     *
     * @var string
     */
    private const SCHEME_STRIP = '/[\x00-\x20\x{7F}-\x{9F}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}'
        . '\x{3000}\x{FEFF}]/u';

    /**
     * Stands in for a decoded lone surrogate, which UTF-8 cannot hold: like the surrogate, it is no letter, no
     * whitespace and no probe-removed character.
     *
     * @var string
     */
    private const SURROGATE_STANDIN = "\u{E000}";

    /**
     * The text before a token, then the token: a comment, CDATA section or processing instruction up to its first
     * closer, a close tag (group 3), or any other tag (group 4 names an open tag) up to a `>` outside quotes. It stops
     * at a `<` none of these closes.
     *
     * @var string
     */
    private const TOKEN = '~\G([^<]*+)(<(?:!--(?:[^-]++|-(?!->))*+-->|!\[CDATA\[(?:[^\]]++|\](?!\]>))*+\]\]>'
        . '|\?(?:[^?]++|\?(?!>))*+\?>|/([A-Za-z][A-Za-z0-9_:.-]*+)' . self::WS . '*+>'
        . '|(?!!--|!\[CDATA\[|\?)([A-Za-z][A-Za-z0-9_:.-]*+)?(?:[^"\'<>]++|"[^"]*+"|\'[^\']*+\')*+>))~u';

    /**
     * Small enough that `preg_match_all` over it stays under the PCRE match limit.
     *
     * @var int
     */
    private const BATCH_BYTES = 8192;

    /**
     * @var string
     */
    private const CLOSE_TAG = '~^</([A-Za-z][A-Za-z0-9_:.-]*)' . self::WS . '*>\z~u';

    /**
     * @var string
     */
    private const NAME_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_:.-';

    /**
     * One attribute (name, then a double-quoted, single-quoted or bare value) or a run of skipped characters. An
     * unclosed quote runs to the end. Every repeat is over one class, so a long run stays under the PCRE match limit.
     *
     * @var string
     */
    private const ATTR = '~\G' . self::WS . '*+(?:([A-Za-z_:][A-Za-z0-9_:.-]*+)(?:' . self::WS . '*+=' . self::WS
        . '*+(?:"([^"]*+)"?|\'([^\']*+)\'?|([^>' . self::WS_CHARS . ']*+)))?|[^A-Za-z_:' . self::WS_CHARS . ']++)~u';

    /**
     * @var string
     */
    private const TRIM = '~^' . self::WS . '+|' . self::WS . '+\z~u';

    /**
     * @var string
     */
    private const WS_RUN = '~' . self::WS . '+~u';

    /**
     * @var string
     */
    private const SELF_CLOSED_TAIL = '~/>' . self::WS . '*\z~u';

    /**
     * @var string
     */
    private const CLOSED_TAIL = '~</svg>' . self::WS . '*\z~iu';

    /**
     * @var string
     */
    private const CSS_ESCAPE = '~\\\\([0-9a-fA-F]{1,6}' . self::WS . '?|.)~su';

    /**
     * @var array<string>
     */
    private const ALLOWED_TAGS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc',
        'switch', 'path', 'rect', 'circle', 'ellipse', 'line',
        'polyline', 'polygon', 'text', 'tspan', 'textPath', 'marker',
        'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask',
        'pattern', 'filter', 'feGaussianBlur', 'feOffset', 'feBlend',
        'feColorMatrix', 'feComponentTransfer', 'feFuncA', 'feFuncR',
        'feFuncG', 'feFuncB', 'feComposite', 'feFlood', 'feMerge',
        'feMergeNode', 'feMorphology', 'feTile', 'feTurbulence',
        'feDropShadow', 'feImage', 'feDisplacementMap',
    ];

    /**
     * Looked up in lower case like carve-js, so the two camel-case names never match there either.
     *
     * @var array<string>
     */
    private const ANIMATION_TAGS = ['animate', 'animatetransform', 'animatemotion', 'set', 'mpath'];

    /**
     * Matched in lower case.
     *
     * @var array<string>
     */
    private const ALLOWED_ATTRS = [
        'd', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx',
        'cy', 'r', 'rx', 'ry', 'width', 'height', 'viewbox',
        'points', 'transform', 'pathlength', 'fill', 'fill-opacity',
        'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap',
        'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray',
        'stroke-dashoffset', 'stroke-opacity', 'opacity', 'color', 'offset',
        'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform',
        'spreadmethod', 'patternunits', 'patterntransform', 'patterncontentunits',
        'clippathunits', 'maskunits', 'maskcontentunits', 'markerwidth',
        'markerheight', 'markerunits', 'orient', 'refx', 'refy',
        'preserveaspectratio', 'font-family', 'font-size', 'font-weight',
        'font-style', 'text-anchor', 'dominant-baseline', 'letter-spacing',
        'word-spacing', 'clip-path', 'clip-rule', 'mask', 'marker-start',
        'marker-mid', 'marker-end', 'stddeviation', 'in', 'in2',
        'result', 'mode', 'operator', 'values', 'type',
        'flood-color', 'flood-opacity', 'attributename', 'begin', 'dur',
        'from', 'to', 'repeatcount', 'keytimes', 'keysplines',
        'calcmode', 'additive', 'accumulate', 'class', 'id', 'role',
        'xmlns', 'xmlns:xlink', 'xml:space', 'version',
    ];

    /**
     * The same list as the core renderer's default deny list, kept separately as in carve-js.
     *
     * @var array<string>
     */
    private const DANGEROUS_URL_SCHEMES = [
        'javascript', 'vbscript', 'data', 'file', 'ms-msdt',
        'ms-office', 'ms-word', 'ms-excel', 'ms-powerpoint', 'ms-access',
        'ms-visio', 'ms-project', 'ms-publisher', 'ms-infopath', 'ms-spd',
        'ms-search', 'search-ms', 'ms-cxh', 'ms-cxh-full', 'shell',
        'vscode', 'vscode-insiders', 'jar',
    ];

    /**
     * Values that may only hold a local `#id` reference or a literal; SMIL lists are checked per `;` entry.
     *
     * @var array<string>
     */
    private const REF_VALUE_ATTRS = [
        'fill', 'stroke', 'filter', 'clip-path', 'mask',
        'marker-start', 'marker-mid', 'marker-end', 'color', 'stop-color',
        'flood-color', 'values', 'from', 'to', 'by',
    ];

    /**
     * @var array<string>
     */
    private const ANIMATION_VALUE_ATTRS = ['values', 'from', 'to', 'by'];

    /**
     * The named references that can spell a scheme; decoded for checks only, never for output.
     *
     * @var array<string, string>
     */
    private const NAMED_REFS = [
        'colon' => ':',
        'semi' => ';',
        'sol' => '/',
        'tab' => "\t",
        'newline' => "\n",
        'lpar' => '(',
        'rpar' => ')',
        'amp' => '&',
        'quot' => '"',
        'apos' => "'",
        'nbsp' => "\u{A0}",
    ];

    /**
     * @var array<string>
     */
    private array $out = [];

    /**
     * @var array<string>
     */
    private array $dropStack = [];

    /**
     * @var array<array{string, int, bool}> Name, the output index where its content starts, and whether it wrote
     *   `xmlns:xlink`.
     */
    private array $kept = [];

    /**
     * An `xlink:href` was written with no `xmlns:xlink` in scope (carve#6782).
     */
    private bool $bindXlink = false;

    /**
     * The tag being opened wrote `xlink:href` or `xmlns:xlink`.
     */
    private bool $xlinkUsed = false;

    private bool $xlinkDeclared = false;

    /**
     * The kept open elements that wrote `xmlns:xlink`.
     */
    private int $xlinkScopes = 0;

    private bool $sawRoot = false;

    private bool $rootSelfClosed = false;

    /**
     * The lists above keyed by entry, built once: `in_array()` over the attribute list cost more than the rest of
     * an attribute's checks.
     *
     * @var array<string, array<string, true>>
     */
    private static array $sets = [];

    private function __construct(private SvgSanitizeOptions $opts)
    {
        self::$sets = self::$sets ?: [
            'tags' => array_fill_keys(self::ALLOWED_TAGS, true),
            'animationTags' => array_fill_keys(self::ANIMATION_TAGS, true),
            'attrs' => array_fill_keys(self::ALLOWED_ATTRS, true),
            'refValueAttrs' => array_fill_keys(self::REF_VALUE_ATTRS, true),
            'animationValueAttrs' => array_fill_keys(self::ANIMATION_VALUE_ATTRS, true),
            'dangerousSchemes' => array_fill_keys(self::DANGEROUS_URL_SCHEMES, true),
        ];
    }

    /**
     * Sanitize an SVG source string.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Extension\SvgSanitizeOptions $opts
     *
     * @return array{svg: string, ok: bool} `ok` is true when the input is one well-formed `<svg>` root; when it is
     *   false, `svg` is empty and a caller shows the source as text, never the input.
     */
    public static function sanitize(string $source, SvgSanitizeOptions $opts = new SvgSanitizeOptions()): array
    {
        $state = new self($opts);

        return $state->run($source);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use Closure;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\NodeExporter;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\HeadingShift;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Html\InlineRenderer;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\RenderState;
use MarkupCarve\Carve\Html\Social;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Include\Expander;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Facts;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * One run of an export (carve-js `src/export/common.ts`): the resolved copy of the tree, the losses, the derived-text
 * budget and the text of the nodes whose output does not depend on the target.
 *
 * @internal
 */
final class Exporter
{
    /**
     * The loss codes only the exports report, beside the render-loss codes of the catalog they share with HTML.
     *
     * @var array<string>
     */
    public const LOSS_CODES = [
        'markdown-container-flattened', 'markdown-caption-flattened', 'markdown-attributes-dropped', 'fence-title-dropped',
        'raw-html-escaped', 'table-header-row-demoted', 'table-header-cell-demoted', 'list-style-dropped', 'table-span-flattened',
        'ruby-flattened', 'editorial-comment-flattened',
    ];

    /**
     * The bound of a recursive walk, above the parser's own nesting limit, for supplied trees.
     *
     * @var int
     */
    public const MAX_DEPTH = 1000;

    /**
     * The options every export reads, beside the target's own.
     *
     * @var array<string>
     */
    private const OPTIONS = ['smartTypography', 'strictLosses', 'maxLosses', 'urlPolicy', 'extensions', 'profile'];

    /**
     * @var int
     */
    public const DERIVED_TEXT_BYTES = 1000000;

    /**
     * The plain text of the inline types whose text is one field behind a prefix.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const PLAIN_FIELD = [
        'text' => ['value', ''],
        'code' => ['value', ''],
        'literal_inline' => ['value', ''],
        'math' => ['value', ''],
        'critic_comment' => ['value', ''],
        'image' => ['alt', ''],
        'abbreviation' => ['key', ''],
        'tag' => ['name', '#'],
        'citation_group' => ['raw', ''],
    ];

    /**
     * @var array<string, string>
     */
    private const PLAIN_FIXED = [
        'soft_break' => ' ',
        'hard_break' => ' ',
        'non_breaking_space' => ' ',
        'comment' => '',
        'raw_inline' => '',
    ];

    public bool $smartTypography;

    /**
     * The quote glyphs smart typography writes (C2-X-075), or null for those of C2-H-078.
     *
     * @var array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    public ?array $quotes;

    public RenderProfile $profile;

    /**
     * @var array<array{0: string, 1: string, 2: string, 3: \MarkupCarve\Carve\Node|null}>
     */
    public array $losses = [];

    public int $derivedLeft = self::DERIVED_TEXT_BYTES;

    public bool $derivedReported = false;

    public int $depth = 0;

    public int $linkDepth = 0;

    /**
     * Whether `social` gives any URL source (C2-H-126), so an export without it skips the lookup.
     */
    public readonly bool $social;

    private RenderState $state;

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private array $extensions = [];

    /**
     * @var array<string, string> The source texts by file, for the positions of an exporter's readonly node.
     */
    private array $texts = [];

    /**
     * @param string $target `markdown`, `plain` or `ansi`.
     * @param \MarkupCarve\Carve\Node $document The resolved copy.
     * @param \MarkupCarve\Carve\Options $options
     * @param \MarkupCarve\Carve\Resolve\Facts|null $facts
     */
    private function __construct(
        public readonly string $target,
        public readonly Node $document,
        private Options $options,
        ?Facts $facts,
    ) {
        $this->smartTypography = $options->smartTypography;
        $this->quotes = $options->textQuotes();
        $this->profile = $options->profile;
        $this->social = $options->resolveMention !== null || $options->resolveTag !== null
            || $options->mentionUrl !== null || $options->tagUrl !== null;
        $this->state = new RenderState($document, $options, null, $facts);
        foreach ($options->extensions as $definition) {
            $this->extensions[$definition->name] = $definition;
        }
    }

    /**
     * Checks the options, validates the tree and resolves a copy of it, so the caller's tree is not changed.
     *
     * @param string $target
     * @param \MarkupCarve\Carve\Node|array<string, mixed> $tree
     * @param array<string, mixed> $options
     *
     * @return self
     */
    public static function start(string $target, Node|array $tree, array $options): self
    {
        self::checkOptionNames($target, $options);
        if (isset($options['extensions']) && is_array($options['extensions'])) {
            $definitions = [];
            foreach ($options['extensions'] as $extension) {
                if ($extension instanceof ExtensionProvider) {
                    array_push($definitions, ...$extension->definitions());
                } else {
                    $definitions[] = $extension;
                }
            }
            $options['extensions'] = $definitions;
        }
        $opts = Options::from($options);
        $resolve = Closure::bind(
            static fn (Node|array $t, Options $o): array => Engine::resolvedTree($t, $o, true, true),
            null,
            Engine::class,
        );
        [$document, $source, $facts] = PlainText::withTextTypography(
            $opts->smartTypography,
            $opts->quotes,
            static fn (): array => $resolve($tree, $opts),
        );
        HeadingShift::apply($document, $opts->headingShift, $opts->rendered);
        $x = new self($target, $document, $opts, $facts);
        $x->texts = $source === null ? [] : ['' => $source] + $document->includeSources;
        $above = $opts->headingShift !== 0 ? HeadingShift::firstAboveSix($document) : null;
        if ($above !== null) {
            $x->loss($above, HeadingShift::CODE, Message::fill(HeadingShift::CODE, ['shift' => $opts->headingShift]));
        }

        return $x;
    }

    /**
     * Refuses an option the export of `$target` does not read; `useColors` of the ANSI export is checked by its caller.
     *
     * @param string $target
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError
     */
    public static function checkOptionNames(string $target, array $options): void
    {
        foreach (array_keys($options) as $name) {
            // C2-H-209: the Markdown export reads `headingShift`; the plain-text and ANSI exports refuse it.
            if ($name === 'headingShift' && $target !== 'markdown') {
                throw new OptionError('option headingShift: not read by the ' . $target . ' export', path: '/headingShift');
            }
            // C2-H-126: the Markdown export reads `social`; the plain-text and ANSI exports refuse it as unknown.
            $own = $target === 'markdown' ? ['headingShift', 'social'] : ['headingShift'];
            if (!in_array($name, [...self::OPTIONS, ...$own], true)) {
                throw new OptionError('unknown option ' . $name);
            }
        }
    }

    /**
     * @param string $output
     * @param bool $strict
     *
     * @throws \MarkupCarve\Carve\Export\CarveExportError Under `strictLosses` when the export lost something.
     *
     * @return \MarkupCarve\Carve\Export\ExportResult
     */
    public function finish(string $output, bool $strict): ExportResult
    {
        $diagnostics = [];
        if ($this->losses !== []) {
            $paths = Findings::paths($this->document);
            foreach ($this->losses as [$code, $severity, $message, $node]) {
                $path = $node === null ? '' : ($paths[$node] ?? null);
                $start = -1;
                $end = -1;
                if ($node !== null && $node->start >= 0) {
                    $start = $node->start;
                    $end = $node->end;
                }
                $diagnostics[] = new Diagnostic($code, $severity, 'render-loss', $message, $path, $start, $end, $node?->file);
            }
        }
        // C2-H-205: the cap keeps the first losses and changes no output; strictLosses counts the suppressed ones too.
        $kept = array_slice($diagnostics, 0, $this->options->maxLosses);
        $suppressed = count($diagnostics) - count($kept);
        if ($strict && $diagnostics !== []) {
            throw new CarveExportError($kept, $suppressed);
        }

        return new ExportResult($output, $kept, $suppressed);
    }

    /**
     * Runs a target writer with plain text writing the quote glyphs of this export.
     *
     * @param \Closure(): string $write
     *
     * @return string
     */
    public function write(Closure $write): string
    {
        return PlainText::withTextTypography($this->smartTypography, $this->quotes, $write);
    }

    /**
     * C2-H-126: the URL `social` gives for a mention or a tag, or null.
     *
     * @param bool $mention
     * @param string $name
     *
     * @return string|null
     */
    public function socialUrl(bool $mention, string $name): ?string
    {
        return Social::url($this->options, $mention, $name);
    }

    public function renderState(): RenderState
    {
        return $this->state;
    }

    public function profileLoss(Node $node): void
    {
        $this->loss(
            $node,
            'profile-construct-degraded',
            'Degraded a construct the profile "' . $this->profile->value . '" does not allow: ' . $node->type . '.',
        );
    }

    public function reportSilentProfile(Node $node, Profile $profile): void
    {
        if ($node->type === 'paragraph') {
            foreach ($node->children ?? [] as $child) {
                if ($child->type === 'comment' && !$profile->allowsInline($child)) {
                    $this->profileLoss($child);
                }
            }
        }
        if (Profile::reportsSilentType($node->type) && !$this->allowsExportBlock($node, $profile)) {
            $this->profileLoss($node);
        }
    }

    public function allowsExportBlock(Node $node, Profile $profile): bool
    {
        return $profile->allowsBlock($node, $this->depth) && $profile->allowsBlockType($node->type);
    }

    public function loss(?Node $node, string $code, string $message, string $severity = 'warning'): void
    {
        $this->losses[] = [$code, $severity, $message, $node];
    }

    /**
     * Write a qualified extension with its registered target callback, or its core fallback.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param \Closure(): string $fallback
     */
    public function extensionOutput(Node $node, Closure $fallback): string
    {
        $exporter = $this->extensionExporter($node);
        if ($exporter === null) {
            return $fallback();
        }

        $host = new ExportHost($this->target, $fallback, $this->texts);

        return $exporter->export($host->typedMap()->typed($node), $host);
    }

    /**
     * Whether a registered extension writes this node for the target.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    public function hasExtensionExporter(Node $node): bool
    {
        return $this->extensionExporter($node) !== null;
    }

    private function extensionExporter(Node $node): ?NodeExporter
    {
        $name = PlainText::str($node->f['name'] ?? '');
        $version = $node->f['version'] ?? null;
        $definition = $this->extensions[$name] ?? null;

        return $definition !== null && $definition->version === $version
            ? ($definition->exporters[$this->target] ?? null) : null;
    }

    /**
     * Descends one level of the tree, refusing a supplied tree nested past `MAX_DEPTH`.
     *
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @throws \MarkupCarve\Carve\OptionError
     *
     * @return T
     */
    public function nested(Closure $run): mixed
    {
        if ($this->depth >= self::MAX_DEPTH) {
            throw new OptionError('option document: nested deeper than ' . self::MAX_DEPTH . ' levels');
        }
        $this->depth++;
        try {
            return $run();
        } finally {
            $this->depth--;
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @return T
     */
    public function insideLink(Closure $run): mixed
    {
        $this->linkDepth++;
        try {
            return $run();
        } finally {
            $this->linkDepth--;
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $run
     *
     * @return T
     */
    public function outsideLinks(Closure $run): mixed
    {
        $depth = $this->linkDepth;
        $this->linkDepth = 0;
        try {
            return $run();
        } finally {
            $this->linkDepth = $depth;
        }
    }

    /**
     * C2-H-201: takes `$text` from the budget of derived text. Past the budget the caller writes the plain form, and the
     * first such occurrence is reported.
     *
     * @param \MarkupCarve\Carve\Node|null $node
     * @param string $text
     *
     * @return bool
     */
    public function drawDerived(?Node $node, string $text): bool
    {
        $cost = strlen($text);
        if ($cost <= $this->derivedLeft) {
            $this->derivedLeft -= $cost;

            return true;
        }
        if (!$this->derivedReported) {
            $this->derivedReported = true;
            $this->loss($node, 'derived-text-budget', 'Wrote an abbreviation or a cross-reference in its plain form: '
                . 'the derived text of this render reached its budget of ' . self::DERIVED_TEXT_BYTES . ' bytes');
        }

        return false;
    }

    /**
     * The destination of a link or an image, empty where the URL policy denies its scheme (reported on `$node`).
     *
     * @param string $url
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    public function allowedDestination(string $url, Node $node): string
    {
        if (UrlPolicy::passes($url, $this->options)) {
            return $url;
        }
        $message = $node->type === 'image' ? 'Blanked a denied image source' : 'Blanked a denied destination scheme';
        $this->loss($node, 'destination-denied', $message, 'error');

        return '';
    }

    public function rawDropped(Node $node, bool $block): void
    {
        $this->loss($node, 'raw-format-dropped', 'Dropped ' . ($block ? 'block' : 'inline') . ' raw format "'
            . self::str($node->f['format'] ?? '') . '" while rendering ' . $this->target);
    }

    public function smartText(Node $node): string
    {
        $source = self::str($node->f['source'] ?? '');
        if (!$this->smartTypography) {
            return $source;
        }
        if ($this->quotes !== null) {
            return PlainText::quotedGlyph($node, $this->quotes);
        }
        $glyph = $node->f['glyph'] ?? null;
        if (is_string($glyph)) {
            return $glyph;
        }

        return Tables::SMART_GLYPHS[self::str($node->f['kind'] ?? '')] ?? $source;
    }

    /**
     * C2-H-086, C2-H-139: the label part of an unresolved reference as typed, then its attribute block as text.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $key
     *
     * @return string
     */
    public static function referenceLabel(Node $node, string $key): string
    {
        $label = match ($node->f['refForm'] ?? null) {
            'collapsed' => '[]',
            'shortcut' => '',
            default => '[' . $key . ']',
        };
        $attrs = $node->attrs();
        $lang = $node->f['lang'] ?? null;

        return $label . InlineRenderer::attributeText($attrs instanceof Attrs ? $attrs : null, is_string($lang) ? $lang : null);
    }

    /**
     * Whether a link or an image is a reference that found no definition.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    public static function isUnresolved(Node $node): bool
    {
        return isset($node->f['key']) && !isset($node->f[$node->type === 'link' ? 'href' : 'src']);
    }

    /**
     * The tooltip of a link or an image: its own, or that of the definition its key found.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string|null
     */
    public function tooltip(Node $node): ?string
    {
        $own = $node->f['tooltip'] ?? null;
        if (is_string($own)) {
            return $own;
        }
        $tooltip = $this->linkDefinition($node)?->f['tooltip'] ?? null;

        return is_string($tooltip) ? $tooltip : null;
    }

    /**
     * The link reference definition a reference link or image resolves to.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    public function linkDefinition(Node $node): ?Node
    {
        if ($node->linkDefinition !== null) {
            return $node->linkDefinition;
        }
        $key = $node->f['key'] ?? null;

        return is_string($key) ? $this->state->linkDefs[$key] ?? null : null;
    }

    /**
     * The text a cross-reference stands for, or its source where it found no target.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return array{0: string, 1: bool} The text and whether the reference resolved.
     */
    public function xrefText(Node $node): array
    {
        $key = self::str($node->f['key'] ?? '');
        $text = isset($node->f['href']) ? $this->state->xrefText($key) : null;
        if ($text === null) {
            return ['</#' . $key . '>', false];
        }

        return [$this->drawDerived($node, $text) ? $text : $key, true];
    }

    /**
     * C2-H-133: an include that was not expanded is written as its source line, and reported.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    public function unexpandedInclude(Node $node): string
    {
        $this->loss($node, 'include-unresolved', Message::fill('include-unresolved', ['path' => Expander::shownPath($node)]));

        return HtmlRenderer::includeText($node);
    }

    public static function noteNumber(Node $node): ?int
    {
        $number = $node->f['number'] ?? null;

        return is_int($number) ? $number : null;
    }

    /**
     * C2-H-069: a comment-only line takes one line break with it, the one behind it, or the one before it where the
     * content ends with the comment. `$nested` is true for the children of an inline node.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $at
     * @param bool $nested
     *
     * @return bool
     */
    public static function isSkippedBreak(array $nodes, int $at, bool $nested): bool
    {
        return self::isCommentOnlyLine($nodes, $at - 1, -1, false, $nested) || self::isCommentOnlyLine($nodes, $at + 1, 1, true, $nested);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $from
     * @param int $step
     * @param bool $atEnd
     * @param bool $nested
     *
     * @return bool
     */
    private static function isCommentOnlyLine(array $nodes, int $from, int $step, bool $atEnd, bool $nested): bool
    {
        $comment = false;
        $count = count($nodes);
        for ($at = $from; $at >= 0 && $at < $count; $at += $step) {
            $node = $nodes[$at];
            if ($node->type === 'comment') {
                $comment = true;
            } elseif ($node->type === 'soft_break' || $node->type === 'hard_break') {
                return $comment && !$atEnd;
            } elseif ($node->type !== 'text' || preg_match('/^[ \t]*$/', self::str($node->f['value'] ?? '')) !== 1) {
                return false;
            }
        }

        return $comment && !$nested;
    }

    /**
     * The footnote definitions of the document in source order, the first of each key only.
     *
     * @param \MarkupCarve\Carve\Node $document
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function footnoteDefinitions(Node $document): array
    {
        $found = [];
        $keys = [];
        $visit = static function (array $children) use (&$visit, &$found, &$keys): void {
            foreach ($children as $child) {
                if ($child->type === 'include') {
                    $visit($child->children ?? []);
                }
                $key = self::str($child->f['key'] ?? '');
                if ($child->type !== 'footnote' || isset($keys[$key])) {
                    continue;
                }
                $keys[$key] = true;
                $found[] = $child;
            }
        };
        $visit($document->children ?? []);

        return $found;
    }

    /**
     * Every node of the tree below `$root`, the nodes in fields included.
     *
     * @param \MarkupCarve\Carve\Node $root
     * @param \Closure(\MarkupCarve\Carve\Node): void $visit
     *
     * @return void
     */
    public static function eachNode(Node $root, Closure $visit): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            $visit($node);
            foreach ($node->children ?? [] as $child) {
                $pending[] = $child;
            }
            foreach ($node->f as $value) {
                if ($value instanceof Node) {
                    $pending[] = $value;
                } elseif (is_array($value)) {
                    foreach ($value as $item) {
                        if ($item instanceof Node) {
                            $pending[] = $item;
                        }
                    }
                }
            }
        }
    }

    /**
     * Bidirectional controls the exports never write (U+202A to U+202E, U+2066 to U+2069).
     *
     * @param string $text
     *
     * @return string
     */
    public static function stripBidi(string $text): string
    {
        return (string)preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    }

    /**
     * The text of inline content with no styling, for a measure or a slug.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param array<string, string> $own The text of node types that differ from the plain text, such as for a GFM slug.
     *
     * @return string
     */
    public function plainInlineText(array $nodes, array $own = []): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (isset($own[$node->type])) {
                $out .= $own[$node->type];

                continue;
            }
            $f = $node->f;
            $field = self::PLAIN_FIELD[$node->type] ?? null;
            if ($field !== null) {
                $out .= $field[1] . self::str($f[$field[0]] ?? '');

                continue;
            }
            $out .= self::PLAIN_FIXED[$node->type] ?? $this->plainNode($node, $own);
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string> $own
     *
     * @return string
     */
    private function plainNode(Node $node, array $own): string
    {
        $f = $node->f;

        return match ($node->type) {
            'smart_punctuation' => $this->smartText($node),
            'autolink' => self::str($f['text'] ?? $f['href'] ?? ''),
            'symbol' => ':' . self::str($f['name'] ?? '') . ':',
            'mention' => self::mentionText($node),
            'xref' => $this->plainXref($node),
            'caption_number' => is_int($f['n'] ?? null) ? (string)$f['n'] : '#',
            'ruby' => $this->plainRuby($node),
            default => $this->plainInlineText($node->children ?? [], $own),
        };
    }

    public static function mentionText(Node $node): string
    {
        $label = $node->f['label'] ?? null;

        return is_string($label) ? $label : '@' . self::str($node->f['target'] ?? '');
    }

    private function plainRuby(Node $node): string
    {
        $out = '';
        foreach (PlainText::nodes($node->f['pairs'] ?? []) as $pair) {
            $out .= $this->plainInlineText(PlainText::nodes($pair->f['base'] ?? []));
        }

        return $out;
    }

    private function plainXref(Node $node): string
    {
        $key = self::str($node->f['key'] ?? '');
        $text = isset($node->f['href']) ? $this->state->xrefText($key) : null;

        return $text ?? '</#' . $key . '>';
    }

    /**
     * The fallback of a qualified extension node, or its children.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param bool $block
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function extensionContent(Node $node, bool $block): array
    {
        $fallback = PlainText::nodes($node->f['fallback'] ?? null);
        if ($block) {
            return $fallback !== [] ? $fallback : $node->children ?? [];
        }

        return str_contains(self::str($node->f['name'] ?? ''), '.') && isset($node->f['fallback']) ? $fallback : $node->children ?? [];
    }

    /**
     * The value of an authored key of `$attrs`, matched as written.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string $key
     *
     * @return string|null
     */
    public static function attrValue(?Attrs $attrs, string $key): ?string
    {
        if (!$attrs instanceof Attrs) {
            return null;
        }
        foreach ($attrs->pairs as [$k, $v]) {
            if ($k === $key) {
                return $v;
            }
        }

        return null;
    }

    public static function str(mixed $value): string
    {
        return PlainText::str($value);
    }
}

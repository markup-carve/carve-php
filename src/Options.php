<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use Closure;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\RenderMode;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Option\RuleState;
use MarkupCarve\Carve\Generated\Option\SoftBreak;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Option\UrlPolicy as UrlPolicyOption;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\TypedNodeMap;

/**
 * Validated options of options.json (C2-H-137). Every option of the table is accepted, also the ones
 * that only the formatter or the linter read; an unknown name or a bad value throws CarveOptionError.
 *
 * @internal
 */
final class Options
{
    /**
     * @var array<string, array{type: string}>
     */
    private const FORWARD_OPTIONS = [
        'xrefDisplay' => ['type' => 'boolean', 'readBy' => ['render']],
        'idPrefix' => ['type' => 'string', 'readBy' => ['render']],
    ];

    public HeadingIds $headingIds = HeadingIds::KeepCase;

    /**
     * Keep the heading ids a resolved tree holds instead of generating them under `headingIds`, as an export does.
     */
    public bool $parseIds = false;

    public RenderMode $mode = RenderMode::Interactive;

    public RenderProfile $profile = RenderProfile::Full;

    public bool $rawHtml = false;

    public bool $xhtml = false;

    public bool $stripAuthoredStyle = false;

    /**
     * C2-M-102: the editor that wrote the imported HTML.
     */
    public Adapter $adapter = Adapter::Generic;

    /**
     * C2-M-112: a table with a cell of blocks is imported as a list table.
     */
    public bool $listTable = false;

    /**
     * @var array<\MarkupCarve\Carve\Extension\ExtensionDefinition> C2-X-002, C2-X-033.
     */
    public array $extensions = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\NodeRenderer> The registered renderers by name and version
     *   (C2-X-033).
     */
    public array $rendered = [];

    /**
     * A registered renderer is host code the caller passed, not the standard renderer of its extension.
     */
    public bool $hostRendered = false;

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\NodeRenderer|\MarkupCarve\Carve\Generated\Option\StandardRenderer>
     */
    private array $rendererOptions = [];

    public bool $roundtrip = false;

    public bool $xrefDisplay = false;

    public string $idPrefix = '';

    /**
     * C2-H-075: the semantic span keys from inside out, with what a registered extension sets.
     *
     * @var array<array{0: string, 1: string|null}>
     */
    public array $semanticKeys = self::SEMANTIC_KEYS;

    /**
     * The quote glyphs of a registered extension and its apostrophe, or null for those of C2-H-078.
     *
     * @var array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    public ?array $quotes = null;

    /**
     * @var array<array{0: string, 1: string|null}>
     */
    public const SEMANTIC_KEYS = [['abbr', 'title'], ['time', 'datetime'], ['kbd', null]];

    /**
     * The one renderer option of a catalog row, its values, and whether it is open to any string (`rendererOptions` of
     * `data/extensions.json`); an open locale falls back to its language, then to `en` (C2-X-075).
     *
     * @var array<string, array{0: string, 1: array<string>, 2?: true}>
     */
    private const RENDERER_OPTIONS = [
        'carve.tabs' => ['mode', ['css', 'aria']],
        'carve.codeGroup' => ['mode', ['css', 'aria']],
        'carve.cite' => ['mode', ['numbered', 'author-date']],
        'carve.smartQuotes' => [
            'locale', [
                'en', 'de', 'de-CH', 'fr', 'pl', 'ru', 'ja', 'zh', 'sv', 'da',
                'fi', 'cs', 'hu', 'it', 'es', 'pt', 'nl', 'nb', 'nn', 'uk',
            ],
            true,
        ],
    ];

    public bool $sections = true;

    public bool $smartTypography = true;

    public bool $sourceLines = false;

    public bool $strictLosses = false;

    /**
     * @var array<string, string>
     */
    public array $labels = [];

    /**
     * @var array<string, string>
     */
    public array $symbols = [];

    /**
     * Deny list or allow list of lowercased schemes (C2-H-128).
     *
     * @var array<string, true>
     */
    public array $schemes = [];

    public bool $allowList = false;

    public ?string $mentionUrl = null;

    public ?string $tagUrl = null;

    public ?Closure $resolveMention = null;

    public ?Closure $resolveTag = null;

    public mixed $socialContext = null;

    public bool $socialHasContext = false;

    public ?Closure $includeResolver = null;

    public ?string $includeFile = null;

    public int $includeDepth = Tables::INCLUDE_DEPTH;

    public int $includeBytes = Tables::INCLUDE_BYTES;

    public int $includeDiagnostics = Tables::INCLUDE_DIAGNOSTICS;

    public SoftBreak $softBreak = SoftBreak::Newline;

    /**
     * C2-H-204: the allowed render-loss codes.
     *
     * @var array<string, true>
     */
    public array $allowLosses = [];

    public int $maxLosses = 100;

    /**
     * C2-H-208: the levels every heading of the render view moves down.
     */
    public int $headingShift = 0;

    /**
     * C2-H-206: host HTML for a code block, or null to keep the default.
     *
     * @var \Closure(\MarkupCarve\Carve\Node, string, \MarkupCarve\Carve\Json\TypedNodeMap): mixed|null
     */
    public ?Closure $codeBlockRenderer = null;

    /**
     * The `codeBlockRenderer` as given; the readonly renderer calls it directly.
     */
    public ?Closure $typedCodeBlockRenderer = null;

    /**
     * @param array<string, mixed> $options
     * @param array<string>|null $stages
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return self
     */
    public static function from(array $options, ?array $stages = null): self
    {
        $o = new self();
        foreach (Tables::OPTIONS['labels']['default'] as $k => $v) {
            $o->labels[$k] = $v;
        }
        $o->setUrlPolicy([]);
        foreach ($options as $name => $value) {
            try {
                $reads = in_array($name, ['xhtml', 'stripAuthoredStyle'], true)
                    ? ['render'] : self::optionReads((string)$name);
                if ($stages !== null && $reads !== null && array_intersect((array)$reads, $stages) === []) {
                    throw new CarveOptionError($name, 'not read by this call', OptionErrorReason::UnreadOption);
                }
                self::assign($o, (string)$name, $value);
            } catch (CarveOptionError $error) {
                if ($error->option === (string)$name) {
                    throw $error;
                }

                throw new CarveOptionError((string)$name, $error->getMessage(), $error->reason, previous: $error);
            }
        }
        // Choose the channel after all options are read, independent of map order.
        foreach ($o->extensions as $extension) {
            $o->channel($extension);
        }

        return $o;
    }

    private function channel(ExtensionDefinition $extension): void
    {
        $row = $this->rendererOptions === [] ? null : Standard::row($extension->name);
        $renderer = $this->rendererOptions[$extension->name] ?? ($row === null ? null : $this->rendererOptions[$row] ?? null);
        $this->hostRendered = $this->hostRendered || $renderer !== null && !$renderer instanceof StandardRenderer;
        if ($renderer instanceof StandardRenderer) {
            if ($extension->quotes !== null && ($renderer->mode !== null || $renderer->locale !== null)) {
                $bundle = $renderer->locale === null ? SmartQuotes::bundle() : SmartQuotes::bundle($renderer->locale);
                $this->quotes = self::quotesOf($bundle->definitions()[0]);

                return;
            }
            $renderer = $renderer->mode === null
                ? Standard::renderer($extension->name, $this->mode)
                : Standard::renderer($extension->name, $this->mode, $renderer->mode);
        }
        if ($renderer === null) {
            $renderer = $this->mode === RenderMode::Static ? $extension->buildTimeRenderer : $extension->renderer;
            // The renderer of an extension the host defined is host code as well.
            $this->hostRendered = $this->hostRendered
                || $renderer !== null && Standard::definitions($extension->name) === null && Standard::row($extension->name) === null;
        }
        if ($renderer !== null) {
            $this->rendered[$extension->name . "\0" . $extension->version] = $renderer;
        }
    }

    private static function assign(self $o, string $name, mixed $value): void
    {
        if ($name === 'xhtml' || $name === 'stripAuthoredStyle') {
            if (!is_bool($value)) {
                throw new CarveOptionError($name, 'not a boolean');
            }
            $o->{$name} = $value;

            return;
        }
        $o->set($name, $value);
    }

    /**
     * C2-X-075: the quote glyphs derived plain text writes; none while smart typography is off. A profile that degrades
     * smart punctuation keeps them, as 0.1 did.
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    public function textQuotes(): ?array
    {
        return $this->smartTypography ? $this->quotes : null;
    }

    /**
     * @param string $key
     *
     * @return string
     */
    public function label(string $key): string
    {
        return $this->labels[$key] ?? '';
    }

    /**
     * @param string $name
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private function set(string $name, mixed $value): void
    {
        $spec = self::optionSpec($name);
        if ($spec === null) {
            throw new CarveOptionError($name, 'unknown option', OptionErrorReason::UnknownOption);
        }
        if ($spec['type'] === 'boolean') {
            if (!is_bool($value)) {
                throw new CarveOptionError($name, 'not a boolean');
            }
            $this->setBoolean($name, $value);

            return;
        }
        if ($spec['type'] === 'enum') {
            if (!is_string($value) || !in_array($value, (array)$spec['values'], true)) {
                throw new CarveOptionError($name, 'bad value');
            }
            $this->setEnum($name, $value);

            return;
        }
        match ($name) {
            'labels' => $this->labels = array_merge($this->labels, self::stringMap($name, $value)),
            'symbols' => $this->symbols = self::stringMap($name, $value),
            'rules' => self::rules($value),
            'renderers' => $this->setRenderers($value),
            'urlPolicy' => $this->setUrlPolicy($value),
            'social' => $this->setSocial($value),
            'extensions' => $this->setExtensions($value),
            'platforms' => self::platforms($value),
            default => $this->setRenderValue($name, $value),
        };
    }

    /**
     * The current pinned catalog and options whose normative cases are already implemented ahead of its next pin.
     *
     * @return array<string, mixed>|null
     */
    private static function optionSpec(string $name): ?array
    {
        return Tables::OPTIONS[$name] ?? self::FORWARD_OPTIONS[$name] ?? null;
    }

    /**
     * @return array<string>|string|null
     */
    private static function optionReads(string $name): array|string|null
    {
        return Tables::OPTIONS[$name]['readBy'] ?? self::FORWARD_OPTIONS[$name]['readBy'] ?? null;
    }

    /**
     * @param string $name
     * @param mixed $value
     *
     * @return void
     */
    private function setRenderValue(string $name, mixed $value): void
    {
        match ($name) {
            'allowLosses' => $this->setAllowLosses($value),
            'maxLosses' => $this->setMaxLosses($value),
            'headingShift' => $this->headingShift = self::count($name, $value),
            'idPrefix' => $this->setIdPrefix($value),
            'codeBlockRenderer' => $this->setCodeBlockRenderer($value),
            default => $this->includes($value),
        };
    }

    private function setIdPrefix(mixed $value): void
    {
        if (!is_string($value)) {
            throw new CarveOptionError('idPrefix', 'not a string');
        }
        if (preg_match('/[^A-Za-z0-9._~-]/', $value) === 1) {
            throw new CarveOptionError(
                'idPrefix',
                'contains a character outside ASCII letters, digits, hyphens, underscores, dots and tildes',
            );
        }
        $this->idPrefix = $value;
    }

    /**
     * @param string $name
     * @param bool $value
     *
     * @return void
     */
    private function setBoolean(string $name, bool $value): void
    {
        match ($name) {
            'rawHtml' => $this->rawHtml = $value,
            'listTable' => $this->listTable = $value,
            'roundtrip' => $this->roundtrip = $value,
            'xrefDisplay' => $this->xrefDisplay = $value,
            'sections' => $this->sections = $value,
            'smartTypography' => $this->smartTypography = $value,
            'sourceLines' => $this->sourceLines = $value,
            'strictLosses' => $this->strictLosses = $value,
            default => null,
        };
    }

    /**
     * @param string $name
     * @param string $value
     *
     * @return void
     */
    private function setEnum(string $name, string $value): void
    {
        match ($name) {
            'adapter' => $this->adapter = Adapter::from($value),
            'headingIds' => $this->headingIds = HeadingIds::from($value),
            'mode' => $this->mode = RenderMode::from($value),
            'softBreak' => $this->softBreak = SoftBreak::from($value),
            default => $this->profile = RenderProfile::from($value),
        };
    }

    /**
     * @param string $name
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, string>
     */
    private static function stringMap(string $name, mixed $value): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new CarveOptionError($name, 'not a map');
        }
        $out = [];
        foreach ($value as $k => $v) {
            if (!is_string($v)) {
                throw new CarveOptionError($name, 'not a map of strings');
            }
            $out[(string)$k] = $v;
        }

        return $out;
    }

    /**
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private static function rules(mixed $value): void
    {
        if (!is_array($value)) {
            throw new CarveOptionError('rules', 'not a map');
        }
        foreach ($value as $v) {
            if (!is_bool($v) && (!is_string($v) || RuleState::tryFrom($v) === null)) {
                throw new CarveOptionError('rules', 'a rule is on or off');
            }
        }
    }

    /**
     * C2-H-204: every entry is a code of the render-loss channel.
     *
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private function setAllowLosses(mixed $value): void
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new CarveOptionError('allowLosses', 'not a list');
        }
        $this->allowLosses = [];
        foreach ($value as $code) {
            if (!is_string($code) || (Tables::DIAGNOSTICS[$code][1] ?? null) !== Channel::RenderLoss->value) {
                throw new CarveOptionError('allowLosses', json_encode($code) . ' is no render-loss code');
            }
            $this->allowLosses[$code] = true;
        }
    }

    /**
     * C2-H-205: a count.
     *
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private function setMaxLosses(mixed $value): void
    {
        if (!is_int($value) || $value < 0) {
            throw new CarveOptionError('maxLosses', 'not a count');
        }
        $this->maxLosses = $value;
    }

    /**
     * A count up to the maximum of its options.json row, if it has one.
     *
     * @param string $name
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return int
     */
    private static function count(string $name, mixed $value): int
    {
        if (!is_int($value) || $value < 0) {
            throw new CarveOptionError($name, 'not a count');
        }
        $maximum = Tables::COUNT_MAXIMA[$name] ?? null;
        if ($maximum !== null && $value > $maximum) {
            throw new CarveOptionError($name, 'above its maximum ' . $maximum);
        }

        return $value;
    }

    /**
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private function setCodeBlockRenderer(mixed $value): void
    {
        if ($value !== null && !$value instanceof Closure) {
            throw new CarveOptionError('codeBlockRenderer', 'not a function');
        }
        $this->typedCodeBlockRenderer = $value;
        // D3: the callback takes readonly nodes; the engine renderer hands it the readonly form of its code block.
        $this->codeBlockRenderer = $value === null ? null : static fn (
            Node $node,
            string $html,
            ?TypedNodeMap $map = null,
        ): mixed => $value(($map ?? new TypedNodeMap())->typed($node), $html);
    }

    /**
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function setRenderers(mixed $value): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new CarveOptionError('renderers', 'not a map');
        }
        $validated = [];
        foreach ($value as $name => $renderer) {
            if (!is_string($name)) {
                throw new CarveOptionError('renderers', 'invalid renderer name');
            }
            if ($renderer instanceof Closure) {
                $validated[$name] = new ClosureRenderer($renderer);

                continue;
            }
            if ($renderer instanceof NodeRenderer) {
                $validated[$name] = $renderer;

                continue;
            }
            if ($renderer === 'standard' && (Standard::rendered($name) || Standard::definitions($name) !== null)) {
                $validated[$name] = new StandardRenderer();

                continue;
            }
            $option = self::RENDERER_OPTIONS[$name] ?? null;
            if (
                $option === null
                || !is_array($renderer) || array_keys($renderer) !== ['standard']
                || !is_array($renderer['standard']) || array_keys($renderer['standard']) !== [$option[0]]
                || !is_string($renderer['standard'][$option[0]])
                || (!isset($option[2]) && !in_array($renderer['standard'][$option[0]], $option[1], true))
            ) {
                throw new CarveOptionError('renderers', 'invalid renderer ' . (string)$name);
            }
            $setting = $renderer['standard'][$option[0]];
            $validated[$name] = $option[0] === 'mode' ? new StandardRenderer(mode: $setting) : new StandardRenderer(locale: $setting);
        }
        $this->rendererOptions = $validated + self::registeredRenderers($validated);
    }

    /**
     * C2-X-072: a row that registers others, as `carve.glossary` does `carve.term`, gives each its standard renderer.
     *
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer|\MarkupCarve\Carve\Generated\Option\StandardRenderer> $renderers
     *
     * @return array<string, \MarkupCarve\Carve\Generated\Option\StandardRenderer>
     */
    private static function registeredRenderers(array $renderers): array
    {
        $registered = [];
        foreach ($renderers as $name => $renderer) {
            if (!$renderer instanceof StandardRenderer || $renderer->mode !== null || $renderer->locale !== null) {
                continue;
            }
            foreach (Standard::definitions($name) ?? [] as $definition) {
                if (Standard::renderer($definition->name, RenderMode::Interactive) !== null) {
                    $registered[$definition->name] = $renderer;
                }
            }
        }

        return $registered;
    }

    /**
     * C2-H-128, C2-H-137: a deny list or an allow list, never both; an empty object is the default.
     *
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private function setUrlPolicy(mixed $value): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new CarveOptionError('urlPolicy', 'not an object');
        }
        foreach (array_keys($value) as $key) {
            if ($key !== 'deny' && $key !== 'allow') {
                throw new CarveOptionError('urlPolicy', 'unknown field ' . $key);
            }
        }
        if (isset($value['deny'], $value['allow'])) {
            throw new CarveOptionError('urlPolicy', 'both a deny list and an allow list');
        }
        $this->allowList = isset($value['allow']);
        $list = $value['allow'] ?? $value['deny'] ?? null;
        if ($list === null) {
            $list = Tables::OPTIONS['urlPolicy']['default']['deny'];
        }
        if (!is_array($list) || !array_is_list($list)) {
            throw new CarveOptionError('urlPolicy', 'not a list of strings');
        }
        $this->schemes = [];
        foreach ($list as $scheme) {
            if (!is_string($scheme)) {
                throw new CarveOptionError('urlPolicy', 'not a list of strings');
            }
            $this->schemes[strtolower($scheme)] = true;
        }
    }

    /**
     * C2-X-033: the effective URL policy as the typed option a render host gives.
     */
    public function urlPolicyOption(): UrlPolicyOption
    {
        $list = array_map(strval(...), array_keys($this->schemes));

        return $this->allowList ? new UrlPolicyOption(allow: $list) : new UrlPolicyOption(deny: $list);
    }

    /**
     * C2-H-126. The spec names no shape (G-render-1); this follows the reference engine:
     * `mentionUrl` and `tagUrl` templates with `{name}`, `resolveMention` and `resolveTag` closures.
     *
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private function setSocial(mixed $value): void
    {
        if ($value === null) {
            return;
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new CarveOptionError('social', 'not an object');
        }
        foreach ($value as $key => $v) {
            if ($key === 'mentionUrl' || $key === 'tagUrl') {
                if (!is_string($v)) {
                    throw new CarveOptionError('social', $key . ' is not a string');
                }
                if (preg_match_all('/\{[A-Za-z0-9_]+\}/', $v, $matches) > 0) {
                    foreach ($matches[0] as $placeholder) {
                        if ($placeholder !== '{name}') {
                            throw new CarveOptionError('social', 'unsupported placeholder ' . $placeholder);
                        }
                    }
                }
                $key === 'mentionUrl' ? $this->mentionUrl = $v : $this->tagUrl = $v;

                continue;
            }
            if ($key === 'context') {
                $this->socialContext = $v;
                $this->socialHasContext = true;

                continue;
            }
            if ($key === 'resolveMention' || $key === 'resolveTag') {
                if (!$v instanceof Closure) {
                    throw new CarveOptionError('social', $key . ' is not a function');
                }
                $key === 'resolveMention' ? $this->resolveMention = $v : $this->resolveTag = $v;

                continue;
            }

            throw new CarveOptionError('social', 'unknown field ' . $key);
        }
    }

    /**
     * The semantic keys (C2-X-066) a definition carries for the host: lowercase names, each once, the core three among
     * them.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */

    /**
     * C2-X-075: the quote glyphs of `$item`; the apostrophe is `’` unless it gives its own (C2-I-105).
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    private static function quotesOf(ExtensionDefinition $item): ?array
    {
        if ($item->quotes === null) {
            return null;
        }

        return [...$item->quotes->toArray(), $item->apostrophe ?? Tables::SMART_GLYPHS['apostrophe']];
    }

    /**
     * @internal
     *
     * @param array<\MarkupCarve\Carve\Extension\SemanticKey> $keys
     *
     * @return array<array{0: string, 1: string|null}>
     */
    public static function semanticPairs(array $keys): array
    {
        $pairs = [];
        foreach ($keys as $key) {
            $pairs[] = [$key->key, $key->attribute];
        }

        return $pairs;
    }

    private static function checkHostFields(ExtensionDefinition $item): void
    {
        if ($item->semanticKeys === null) {
            return;
        }
        $names = [];
        foreach ($item->semanticKeys as $semantic) {
            [$key, $target] = [$semantic->key, $semantic->attribute];
            if (
                preg_match('/^[a-z]+$/', $key) !== 1 || isset($names[$key])
                || ($target !== null && preg_match('/^[a-z-]+$/', $target) !== 1)
            ) {
                throw new CarveOptionError('extensions', 'invalid semantic keys');
            }
            $names[$key] = true;
        }
        if (!isset($names['abbr'], $names['time'], $names['kbd'])) {
            throw new CarveOptionError('extensions', 'invalid semantic keys');
        }
    }

    /**
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private function setExtensions(mixed $value): void
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new CarveOptionError('extensions', 'not a list');
        }
        $expanded = [];
        $fromCatalog = [];
        $this->semanticKeys = self::SEMANTIC_KEYS;
        $this->quotes = null;
        foreach ($value as $item) {
            if (is_string($item)) {
                $standard = Standard::definitions($item);
                if ($standard === null) {
                    throw new CarveOptionError('extensions', 'an invalid extension registration');
                }
                // A catalog name enables its definitions once, so `carve.tabs` and `carve.tab` may both be listed.
                foreach ($standard as $definition) {
                    if (!isset($fromCatalog[$definition->name])) {
                        $fromCatalog[$definition->name] = true;
                        $expanded[] = $definition;
                    }
                }
            } else {
                $expanded[] = $item;
            }
        }
        $names = [];
        $claims = [];
        foreach ($expanded as $item) {
            if (!$item instanceof ExtensionDefinition) {
                throw new CarveOptionError('extensions', 'an invalid extension registration');
            }
            if (isset($names[$item->name])) {
                throw new CarveOptionError('extensions', 'duplicate name ' . $item->name);
            }
            $names[$item->name] = true;
            self::checkHostFields($item);
            if ($item->semanticKeys !== null) {
                $this->semanticKeys = self::semanticPairs($item->semanticKeys);
            }
            if ($item->quotes !== null) {
                $this->quotes = self::quotesOf($item);
            }
            // C2-X-014: two enabled matchers cannot claim one core node.
            $claim = $item->matcher === null ? null : $item->matcher->form->value . ':' . $item->matcher->name;
            if ($claim !== null && isset($claims[$claim])) {
                throw new CarveOptionError('extensions', 'duplicate claim ' . $claim);
            }
            $claims[(string)$claim] = true;
        }
        $this->extensions = $expanded;
    }

    /**
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private static function platforms(mixed $value): void
    {
        $allowed = Tables::OPTIONS['platforms']['values'];
        if (!is_array($value) || !array_is_list($value)) {
            throw new CarveOptionError('platforms', 'not a list');
        }
        foreach ($value as $item) {
            if (!in_array($item, (array)$allowed, true)) {
                throw new CarveOptionError('platforms', 'unknown platform');
            }
        }
    }

    /**
     * @param mixed $value
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return void
     */
    private function includes(mixed $value): void
    {
        if ($value === null) {
            return;
        }
        if ($value instanceof Closure) {
            $this->includeResolver = $value;

            return;
        }
        if (!is_array($value) || !($value['resolver'] ?? null) instanceof Closure) {
            throw new CarveOptionError('includes', 'invalid resolver');
        }
        $this->includeResolver = $value['resolver'];
        foreach ($value as $key => $item) {
            if ($key === 'resolver') {
                continue;
            }
            if ($key === 'file' && ($item === null || is_string($item))) {
                $this->includeFile = $item;

                continue;
            }
            if ($this->includeLimit((string)$key, $item)) {
                continue;
            }

            throw new CarveOptionError('includes', 'invalid field ' . $key);
        }
    }

    /**
     * C2-N-064, C2-N-065, C2-T-024: a host may lower a limit and may not raise it.
     *
     * @param string $key
     * @param mixed $item
     *
     * @return bool Whether `$key` is a limit and `$item` a value it takes.
     */
    private function includeLimit(string $key, mixed $item): bool
    {
        $limit = match ($key) {
            'depth' => Tables::INCLUDE_DEPTH,
            'bytes' => Tables::INCLUDE_BYTES,
            'maxDiagnostics' => Tables::INCLUDE_DIAGNOSTICS,
            default => null,
        };
        if ($limit === null || !is_int($item) || $item < 0 || $item > $limit) {
            return false;
        }
        match ($key) {
            'depth' => $this->includeDepth = $item,
            'bytes' => $this->includeBytes = $item,
            default => $this->includeDiagnostics = $item,
        };

        return true;
    }
}

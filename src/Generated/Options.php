<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use Closure;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\OptionDefault;
use MarkupCarve\Carve\Generated\Option\OptionSelection;
use MarkupCarve\Carve\Generated\Option\Platform;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Option\RenderMode;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\RuleState;
use MarkupCarve\Carve\Generated\Option\Social;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Option\SoftBreak;
use MarkupCarve\Carve\Generated\Option\UrlPolicy;
use MarkupCarve\Carve\Options as LegacyOptions;
use MarkupCarve\Carve\OptionError;

/**
 * Named, immutable options from the pinned 0.2 options table (C2-H-137).
 * Host calls use this type; the legacy adapter remains inside the engine during the facade migration.
 *
 */
final readonly class Options extends OptionSelection
{
    /** @var list<string> Constructor order is the presence-bit order. */
    private const OPTION_NAMES = [
        'adapter', 'alignTables', 'allowLosses', 'codeBlockRenderer', 'extensions', 'headingIds',
        'headingShift', 'includes', 'labels', 'listTable', 'maxLosses', 'maxNodes', 'mode',
        'normalize', 'platforms', 'profile', 'rawHtml', 'renderers', 'roundtrip', 'rules',
        'sections', 'smartTypography', 'social', 'softBreak', 'sourceLines', 'strictLosses',
        'symbols', 'upgrade', 'urlPolicy', 'xrefDisplay', 'idPrefix',
    ];

    public Adapter $adapter;

    public bool $alignTables;

    /** @var list<string> */
    public array $allowLosses;

    public ?Closure $codeBlockRenderer;

    /** @var list<ExtensionDefinition|string> */
    public array $extensions;

    public HeadingIds $headingIds;

    public int $headingShift;

    public ?Includes $includes;

    /** @var array<string, string> */
    public array $labels;

    public bool $listTable;

    public int $maxLosses;

    public ?int $maxNodes;

    public RenderMode $mode;

    public bool $normalize;

    /** @var list<Platform> */
    public array $platforms;

    public RenderProfile $profile;

    public bool $rawHtml;

    public Renderers $renderers;

    public bool $roundtrip;

    /** @var array<string, RuleState|bool> */
    public array $rules;

    public bool $sections;

    public bool $smartTypography;

    public ?Social $social;

    public SoftBreak $softBreak;

    public bool $sourceLines;

    public bool $strictLosses;

    /** @var array<string, string> */
    public array $symbols;

    public bool $upgrade;

    public UrlPolicy $urlPolicy;

    public bool $xrefDisplay;

    public string $idPrefix;

    /**
     * @param list<string>|OptionDefault $allowLosses
     * @param list<ExtensionDefinition|ExtensionProvider|string>|OptionDefault $extensions
     * @param array<string, string>|OptionDefault|null $labels
     * @param list<Platform>|OptionDefault $platforms
     * @param array<string, RuleState|bool>|OptionDefault $rules
     * @param array<string, string>|OptionDefault $symbols
     */
    public function __construct(
        Adapter|OptionDefault $adapter = OptionDefault::Unset,
        bool|OptionDefault $alignTables = OptionDefault::Unset,
        array|OptionDefault $allowLosses = OptionDefault::Unset,
        Closure|OptionDefault|null $codeBlockRenderer = OptionDefault::Unset,
        array|OptionDefault $extensions = OptionDefault::Unset,
        HeadingIds|OptionDefault $headingIds = OptionDefault::Unset,
        int|OptionDefault $headingShift = OptionDefault::Unset,
        Includes|OptionDefault|null $includes = OptionDefault::Unset,
        array|OptionDefault|null $labels = OptionDefault::Unset,
        bool|OptionDefault $listTable = OptionDefault::Unset,
        int|OptionDefault $maxLosses = OptionDefault::Unset,
        int|OptionDefault|null $maxNodes = OptionDefault::Unset,
        RenderMode|OptionDefault $mode = OptionDefault::Unset,
        bool|OptionDefault $normalize = OptionDefault::Unset,
        array|OptionDefault $platforms = OptionDefault::Unset,
        RenderProfile|OptionDefault $profile = OptionDefault::Unset,
        bool|OptionDefault $rawHtml = OptionDefault::Unset,
        Renderers|OptionDefault|null $renderers = OptionDefault::Unset,
        bool|OptionDefault $roundtrip = OptionDefault::Unset,
        array|OptionDefault $rules = OptionDefault::Unset,
        bool|OptionDefault $sections = OptionDefault::Unset,
        bool|OptionDefault $smartTypography = OptionDefault::Unset,
        Social|OptionDefault|null $social = OptionDefault::Unset,
        SoftBreak|OptionDefault $softBreak = OptionDefault::Unset,
        bool|OptionDefault $sourceLines = OptionDefault::Unset,
        bool|OptionDefault $strictLosses = OptionDefault::Unset,
        array|OptionDefault $symbols = OptionDefault::Unset,
        bool|OptionDefault $upgrade = OptionDefault::Unset,
        UrlPolicy|OptionDefault|null $urlPolicy = OptionDefault::Unset,
        bool|OptionDefault $xrefDisplay = OptionDefault::Unset,
        string|OptionDefault $idPrefix = OptionDefault::Unset,
    ) {
        if ($labels === null) {
            throw new OptionError('option labels: not a map', path: '/labels');
        }
        if ($renderers === null) {
            throw new OptionError('option renderers: not a map', path: '/renderers');
        }
        if ($urlPolicy === null) {
            throw new OptionError('option urlPolicy: not an object', path: '/urlPolicy');
        }
        $this->assignImportAndFormat(
            $adapter,
            $alignTables,
            $allowLosses,
            $labels,
            $listTable,
            $maxLosses,
            $maxNodes,
            $normalize,
            $strictLosses,
        );
        $this->assignParseAndLint($extensions, $headingIds, $includes, $platforms, $rules, $upgrade);
        $this->assignRender($codeBlockRenderer, $headingShift, $mode, $profile, $rawHtml, $renderers, $roundtrip, $sections,
            $smartTypography, $social, $softBreak, $sourceLines, $symbols, $urlPolicy, $xrefDisplay, $idPrefix);
        $mask = 0;
        foreach (func_get_args() as $index => $value) {
            if ($index < 31 && $value !== OptionDefault::Unset) {
                $mask |= 1 << $index;
            }
        }
        parent::__construct($mask);
        $this->createLegacy();
    }

    /**
     * @param list<string>|OptionDefault $allowLosses
     * @param array<string, string>|OptionDefault|null $labels
     */
    private function assignImportAndFormat(
        Adapter|OptionDefault $adapter,
        bool|OptionDefault $alignTables,
        array|OptionDefault $allowLosses,
        array|OptionDefault|null $labels,
        bool|OptionDefault $listTable,
        int|OptionDefault $maxLosses,
        int|OptionDefault|null $maxNodes,
        bool|OptionDefault $normalize,
        bool|OptionDefault $strictLosses,
    ): void {
        $this->adapter = $adapter === OptionDefault::Unset ? Adapter::Generic : $adapter;
        $this->alignTables = $alignTables === OptionDefault::Unset ? false : $alignTables;
        $this->allowLosses = $allowLosses === OptionDefault::Unset ? [] : $allowLosses;
        $this->labels = $labels === OptionDefault::Unset || $labels === null ? Tables::OPTIONS['labels']['default'] : $labels;
        $this->listTable = $listTable === OptionDefault::Unset ? false : $listTable;
        $this->maxLosses = $maxLosses === OptionDefault::Unset ? 100 : $maxLosses;
        $this->maxNodes = $maxNodes === OptionDefault::Unset ? null : $maxNodes;
        $this->normalize = $normalize === OptionDefault::Unset ? false : $normalize;
        $this->strictLosses = $strictLosses === OptionDefault::Unset ? false : $strictLosses;
        if ($this->maxNodes !== null && $this->maxNodes < 0) {
            throw new OptionError('option maxNodes: not a count');
        }
    }

    /**
     * @param list<ExtensionDefinition|ExtensionProvider|string>|OptionDefault $extensions
     * @param list<Platform>|OptionDefault $platforms
     * @param array<string, RuleState|bool>|OptionDefault $rules
     */
    private function assignParseAndLint(
        array|OptionDefault $extensions,
        HeadingIds|OptionDefault $headingIds,
        Includes|OptionDefault|null $includes,
        array|OptionDefault $platforms,
        array|OptionDefault $rules,
        bool|OptionDefault $upgrade,
    ): void {
        $this->extensions = $extensions === OptionDefault::Unset ? [] : self::definitionsOf($extensions);
        $this->headingIds = $headingIds === OptionDefault::Unset ? HeadingIds::KeepCase : $headingIds;
        $this->includes = $includes === OptionDefault::Unset ? null : $includes;
        $this->platforms = $platforms === OptionDefault::Unset ? [] : $platforms;
        $this->rules = $rules === OptionDefault::Unset ? [] : $rules;
        $this->upgrade = $upgrade === OptionDefault::Unset ? false : $upgrade;
    }

    /**
     * @param array<string, string>|OptionDefault $symbols
     */
    private function assignRender(
        Closure|OptionDefault|null $codeBlockRenderer,
        int|OptionDefault $headingShift,
        RenderMode|OptionDefault $mode,
        RenderProfile|OptionDefault $profile,
        bool|OptionDefault $rawHtml,
        Renderers|OptionDefault|null $renderers,
        bool|OptionDefault $roundtrip,
        bool|OptionDefault $sections,
        bool|OptionDefault $smartTypography,
        Social|OptionDefault|null $social,
        SoftBreak|OptionDefault $softBreak,
        bool|OptionDefault $sourceLines,
        array|OptionDefault $symbols,
        UrlPolicy|OptionDefault|null $urlPolicy,
        bool|OptionDefault $xrefDisplay,
        string|OptionDefault $idPrefix,
    ): void {
        $this->codeBlockRenderer = $codeBlockRenderer === OptionDefault::Unset ? null : $codeBlockRenderer;
        $this->headingShift = $headingShift === OptionDefault::Unset ? 0 : $headingShift;
        $this->mode = $mode === OptionDefault::Unset ? RenderMode::Interactive : $mode;
        $this->profile = $profile === OptionDefault::Unset ? RenderProfile::Full : $profile;
        $this->rawHtml = $rawHtml === OptionDefault::Unset ? false : $rawHtml;
        $this->renderers = $renderers === OptionDefault::Unset || $renderers === null ? new Renderers() : $renderers;
        $this->roundtrip = $roundtrip === OptionDefault::Unset ? false : $roundtrip;
        $this->sections = $sections === OptionDefault::Unset ? true : $sections;
        $this->smartTypography = $smartTypography === OptionDefault::Unset ? true : $smartTypography;
        $this->social = $social === OptionDefault::Unset ? null : $social;
        $this->softBreak = $softBreak === OptionDefault::Unset ? SoftBreak::Newline : $softBreak;
        $this->sourceLines = $sourceLines === OptionDefault::Unset ? false : $sourceLines;
        $this->symbols = $symbols === OptionDefault::Unset ? [] : $symbols;
        $this->urlPolicy = $urlPolicy === OptionDefault::Unset || $urlPolicy === null
            ? new UrlPolicy(deny: Tables::OPTIONS['urlPolicy']['default']['deny']) : $urlPolicy;
        $this->xrefDisplay = $xrefDisplay === OptionDefault::Unset ? false : $xrefDisplay;
        $this->idPrefix = $idPrefix === OptionDefault::Unset ? '' : $idPrefix;
    }
    public static function defaults(): self
    {
        return new self();
    }

    public function withProfile(RenderProfile $profile): self
    {
        return $this->copy(profile: $profile);
    }

    public function withRawHtml(bool $rawHtml): self
    {
        return $this->copy(rawHtml: $rawHtml);
    }

    public function withHeadingShift(int $headingShift): self
    {
        return $this->copy(headingShift: $headingShift);
    }

    private function copy(?RenderProfile $profile = null, ?bool $rawHtml = null, ?int $headingShift = null): self
    {
        return new self(
            adapter: $this->selected(0) ? $this->adapter : OptionDefault::Unset,
            alignTables: $this->selected(1) ? $this->alignTables : OptionDefault::Unset,
            allowLosses: $this->selected(2) ? $this->allowLosses : OptionDefault::Unset,
            codeBlockRenderer: $this->selected(3) ? $this->codeBlockRenderer : OptionDefault::Unset,
            extensions: $this->selected(4) ? $this->extensions : OptionDefault::Unset,
            headingIds: $this->selected(5) ? $this->headingIds : OptionDefault::Unset,
            headingShift: $headingShift ?? ($this->selected(6) ? $this->headingShift : OptionDefault::Unset),
            includes: $this->selected(7) ? $this->includes : OptionDefault::Unset,
            labels: $this->selected(8) ? $this->labels : OptionDefault::Unset,
            listTable: $this->selected(9) ? $this->listTable : OptionDefault::Unset,
            maxLosses: $this->selected(10) ? $this->maxLosses : OptionDefault::Unset,
            maxNodes: $this->selected(11) ? $this->maxNodes : OptionDefault::Unset,
            mode: $this->selected(12) ? $this->mode : OptionDefault::Unset,
            normalize: $this->selected(13) ? $this->normalize : OptionDefault::Unset,
            platforms: $this->selected(14) ? $this->platforms : OptionDefault::Unset,
            profile: $profile ?? ($this->selected(15) ? $this->profile : OptionDefault::Unset),
            rawHtml: $rawHtml ?? ($this->selected(16) ? $this->rawHtml : OptionDefault::Unset),
            renderers: $this->selected(17) ? $this->renderers : OptionDefault::Unset,
            roundtrip: $this->selected(18) ? $this->roundtrip : OptionDefault::Unset,
            rules: $this->selected(19) ? $this->rules : OptionDefault::Unset,
            sections: $this->selected(20) ? $this->sections : OptionDefault::Unset,
            smartTypography: $this->selected(21) ? $this->smartTypography : OptionDefault::Unset,
            social: $this->selected(22) ? $this->social : OptionDefault::Unset,
            softBreak: $this->selected(23) ? $this->softBreak : OptionDefault::Unset,
            sourceLines: $this->selected(24) ? $this->sourceLines : OptionDefault::Unset,
            strictLosses: $this->selected(25) ? $this->strictLosses : OptionDefault::Unset,
            symbols: $this->selected(26) ? $this->symbols : OptionDefault::Unset,
            upgrade: $this->selected(27) ? $this->upgrade : OptionDefault::Unset,
            urlPolicy: $this->selected(28) ? $this->urlPolicy : OptionDefault::Unset,
            xrefDisplay: $this->selected(29) ? $this->xrefDisplay : OptionDefault::Unset,
            idPrefix: $this->selected(30) ? $this->idPrefix : OptionDefault::Unset,
        );
    }

    /** @internal Conversion boundary for the engine implementation. */
    public function toInternal(): LegacyOptions
    {
        if ($this->maxNodes !== null) {
            throw new OptionError('option maxNodes: HTML only');
        }

        return $this->createLegacy();
    }

    /**
     * @internal Validate explicitly supplied options against the operation's stages.
     *
     * @param list<string> $stages
     */
    public function toInternalFor(array $stages): LegacyOptions
    {
        $this->assertFor($stages);

        return $this->toInternal();
    }

    /**
     * @internal Check the named options before a call consumes them.
     *
     * @param list<string> $stages
     */
    public function assertFor(array $stages): void
    {
        foreach (self::OPTION_NAMES as $index => $name) {
            if (($this->selectionMask() & (1 << $index)) === 0) {
                continue;
            }
            $reads = Tables::OPTIONS[$name]['readBy'];
            if (array_intersect((array) $reads, $stages) === []) {
                throw new OptionError('option ' . $name . ' is not read by this call', path: '/' . $name);
            }
        }
    }

    /** @internal Whether no caller option was explicitly selected. */
    public function isUnselected(): bool
    {
        return $this->selectionMask() === 0;
    }

    /**
     * @internal Conversion boundary for the HTML importer.
     *
     * The HTML importer consumes maxNodes before validating ordinary options.
     *
     * @return array{adapter: string, rawHtml: bool, labels: array<string, string>, listTable: bool,
     *     strictLosses: bool, allowLosses: list<string>, maxLosses: int, maxNodes?: int}
     */
    public function toHtmlImportArray(): array
    {
        $this->assertFor(['import']);
        $input = [
            'adapter' => $this->adapter->value,
            'rawHtml' => $this->rawHtml,
            'labels' => $this->labels,
            'listTable' => $this->listTable,
            'strictLosses' => $this->strictLosses,
            'allowLosses' => $this->allowLosses,
            'maxLosses' => $this->maxLosses,
        ];
        if ($this->maxNodes !== null) {
            $input['maxNodes'] = $this->maxNodes;
        }

        return $input;
    }

    /**
     * @internal Normalize the normative and PHP-only import switches together.
     *
     * @return array<string, bool|int|string|list<string>|array<string, string>>
     */
    public function toDocumentImportArray(?PhpImport $host): array
    {
        return array_merge($this->toHtmlImportArray(), $host?->toArray() ?? []);
    }

    /**
     * @internal Conversion boundary for the formatter until its service takes typed options.
     *
     * @return array{alignTables?: bool, normalize?: bool, extensions?: list<ExtensionDefinition|string>}
     */
    public function toFormatArray(): array
    {
        $this->assertFor(['format']);
        $input = [];
        if ($this->selected(1)) {
            $input['alignTables'] = $this->alignTables;
        }
        if ($this->selected(13)) {
            $input['normalize'] = $this->normalize;
        }
        if ($this->selected(4)) {
            $input['extensions'] = $this->extensions;
        }

        return $input;
    }

    /**
     * @internal The explicitly selected options in the engine's array form, for engine services that still read arrays.
     *
     * @return array<string, mixed>
     */
    public function toSelectedArray(): array
    {
        $all = $this->legacyArray();
        $all['maxNodes'] = $this->maxNodes;
        $out = [];
        foreach (self::OPTION_NAMES as $index => $name) {
            if ($this->selected($index) && array_key_exists($name, $all)) {
                $out[$name] = $all[$name];
            }
        }

        return $out;
    }

    /** The existing validator preserves OptionError text and paths until the facade switch. */
    private function createLegacy(): LegacyOptions
    {
        return LegacyOptions::from($this->legacyArray());
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyArray(): array
    {
        $input = [
            'adapter' => $this->adapter->value,
            'alignTables' => $this->alignTables,
            'allowLosses' => $this->allowLosses,
            'codeBlockRenderer' => $this->codeBlockRenderer,
            'extensions' => $this->renderExtensions(),
            'headingIds' => $this->headingIds->value,
            'headingShift' => $this->headingShift,
            'labels' => $this->labels,
            'listTable' => $this->listTable,
            'maxLosses' => $this->maxLosses,
            'mode' => $this->mode->value,
            'normalize' => $this->normalize,
            'platforms' => array_map(static fn (Platform $platform): string => $platform->value, $this->platforms),
            'profile' => $this->profile->value,
            'rawHtml' => $this->rawHtml,
            'renderers' => $this->renderers->toArray(),
            'roundtrip' => $this->roundtrip,
            'rules' => array_map(
                static fn (RuleState|bool $state): string|bool => $state instanceof RuleState ? $state->value : $state,
                $this->rules,
            ),
            'sections' => $this->sections,
            'smartTypography' => $this->smartTypography,
            'softBreak' => $this->softBreak->value,
            'sourceLines' => $this->sourceLines,
            'strictLosses' => $this->strictLosses,
            'symbols' => $this->symbols,
            'upgrade' => $this->upgrade,
            'urlPolicy' => $this->urlPolicy->toArray(),
            'xrefDisplay' => $this->xrefDisplay,
            'idPrefix' => $this->idPrefix,
        ];
        if ($this->includes !== null) {
            $input['includes'] = $this->includes->toArray();
        }
        if ($this->social !== null) {
            $input['social'] = $this->social->toArray();
        }

        return $input;
    }

    /**
     * The registrations of an `extensions` list, with each provider (a bundle) expanded in place.
     *
     * @param list<ExtensionDefinition|ExtensionProvider|string> $extensions
     *
     * @return list<ExtensionDefinition|string>
     */
    private static function definitionsOf(array $extensions): array
    {
        $out = [];
        foreach ($extensions as $item) {
            if ($item instanceof ExtensionProvider) {
                array_push($out, ...array_values($item->definitions()));
            } else {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @return list<ExtensionDefinition|string> */
    private function renderExtensions(): array
    {
        $renderer = $this->renderers->byName[Citations::CITE] ?? null;
        if (!$renderer instanceof StandardRenderer) {
            return $this->extensions;
        }
        $definitions = Citations::standardDefinitions($renderer->mode ?? Citations::MODES[0]);
        $extensions = [];
        foreach ($this->extensions as $extension) {
            if ($extension === Citations::CITE) {
                array_push($extensions, ...$definitions);
            } else {
                $extensions[] = $extension;
            }
        }

        return $extensions;
    }
}

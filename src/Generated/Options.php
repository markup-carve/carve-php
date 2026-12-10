<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Extension\CitationMode;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Option\ClosureCodeBlockRenderer;
use MarkupCarve\Carve\Generated\Option\CodeBlockRenderer;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\OptionDefault;
use MarkupCarve\Carve\Generated\Option\OptionSelection;
use MarkupCarve\Carve\Generated\Option\Platform;
use MarkupCarve\Carve\Generated\Option\RenderMode;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\RuleState;
use MarkupCarve\Carve\Generated\Option\Social;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Option\SoftBreak;
use MarkupCarve\Carve\Generated\Option\UrlPolicy;
use MarkupCarve\Carve\CarveOptionError;

/**
 * Named, immutable options from the pinned 0.2 options table (C2-H-137).
 * Engine services read it through the internal `OptionsConverter`.
 */
final readonly class Options extends OptionSelection
{
    public Adapter $adapter;

    public bool $alignTables;

    /** @var list<string> */
    public array $allowLosses;

    public ?CodeBlockRenderer $codeBlockRenderer;

    /** @var list<ExtensionDefinition> */
    public array $extensions;

    public HeadingIds $headingIds;

    public int $headingShift;

    public ?Includes $includes;

    /** @var array<string, string> */
    public array $labels;

    public bool $listTable;

    public ?int $maxDepth;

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

    /** @var array<string, RuleState> */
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
     * @param list<ExtensionDefinition|ExtensionProvider|Name>|OptionDefault $extensions
     * @param array<string, string>|OptionDefault $labels
     * @param list<Platform>|OptionDefault $platforms
     * @param array<string, RuleState>|OptionDefault $rules
     * @param array<string, string>|OptionDefault $symbols
     */
    public function __construct(
        Adapter|OptionDefault $adapter = OptionDefault::Unset,
        bool|OptionDefault $alignTables = OptionDefault::Unset,
        array|OptionDefault $allowLosses = OptionDefault::Unset,
        CodeBlockRenderer|Closure|OptionDefault|null $codeBlockRenderer = OptionDefault::Unset,
        array|OptionDefault $extensions = OptionDefault::Unset,
        HeadingIds|OptionDefault $headingIds = OptionDefault::Unset,
        int|OptionDefault $headingShift = OptionDefault::Unset,
        Includes|OptionDefault|null $includes = OptionDefault::Unset,
        array|OptionDefault $labels = OptionDefault::Unset,
        bool|OptionDefault $listTable = OptionDefault::Unset,
        int|OptionDefault $maxLosses = OptionDefault::Unset,
        int|OptionDefault|null $maxNodes = OptionDefault::Unset,
        RenderMode|OptionDefault $mode = OptionDefault::Unset,
        bool|OptionDefault $normalize = OptionDefault::Unset,
        array|OptionDefault $platforms = OptionDefault::Unset,
        RenderProfile|OptionDefault $profile = OptionDefault::Unset,
        bool|OptionDefault $rawHtml = OptionDefault::Unset,
        Renderers|OptionDefault $renderers = OptionDefault::Unset,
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
        UrlPolicy|OptionDefault $urlPolicy = OptionDefault::Unset,
        bool|OptionDefault $xrefDisplay = OptionDefault::Unset,
        string|OptionDefault $idPrefix = OptionDefault::Unset,
        int|OptionDefault|null $maxDepth = OptionDefault::Unset,
    ) {
        $this->assignImportAndFormat(
            $adapter,
            $alignTables,
            $allowLosses,
            $labels,
            $listTable,
            $maxLosses,
            $maxNodes,
            $maxDepth,
            $normalize,
            $strictLosses,
        );
        $this->assignRender($codeBlockRenderer, $headingShift, $mode, $profile, $rawHtml, $renderers, $roundtrip, $sections,
            $smartTypography, $social, $softBreak, $sourceLines, $symbols, $urlPolicy, $xrefDisplay, $idPrefix);
        $this->assignParseAndLint($extensions, $headingIds, $includes, $platforms, $rules, $upgrade);
        $mask = 0;
        foreach (func_get_args() as $index => $value) {
            if ($index < 32 && $value !== OptionDefault::Unset) {
                $mask |= 1 << $index;
            }
        }
        parent::__construct($mask);
        (new OptionsConverter($this))->validate();
    }

    /**
     * @param list<string>|OptionDefault $allowLosses
     * @param array<string, string>|OptionDefault $labels
     */
    private function assignImportAndFormat(
        Adapter|OptionDefault $adapter,
        bool|OptionDefault $alignTables,
        array|OptionDefault $allowLosses,
        array|OptionDefault $labels,
        bool|OptionDefault $listTable,
        int|OptionDefault $maxLosses,
        int|OptionDefault|null $maxNodes,
        int|OptionDefault|null $maxDepth,
        bool|OptionDefault $normalize,
        bool|OptionDefault $strictLosses,
    ): void {
        $this->adapter = $adapter === OptionDefault::Unset ? Adapter::Generic : $adapter;
        $this->alignTables = $alignTables === OptionDefault::Unset ? false : $alignTables;
        $this->allowLosses = $allowLosses === OptionDefault::Unset ? [] : $allowLosses;
        $this->labels = $labels === OptionDefault::Unset ? Tables::OPTIONS['labels']['default'] : $labels;
        $this->listTable = $listTable === OptionDefault::Unset ? false : $listTable;
        $this->maxLosses = $maxLosses === OptionDefault::Unset ? 100 : $maxLosses;
        $this->maxNodes = $maxNodes === OptionDefault::Unset ? null : $maxNodes;
        $this->maxDepth = $maxDepth === OptionDefault::Unset ? null : $maxDepth;
        $this->normalize = $normalize === OptionDefault::Unset ? false : $normalize;
        $this->strictLosses = $strictLosses === OptionDefault::Unset ? false : $strictLosses;
        if ($this->maxNodes !== null && $this->maxNodes < 0) {
            throw new CarveOptionError('maxNodes', 'not a count');
        }
        if ($this->maxDepth !== null && $this->maxDepth < 0) {
            throw new CarveOptionError('maxDepth', 'not a count');
        }
    }

    /**
     * @param list<ExtensionDefinition|ExtensionProvider|Name>|OptionDefault $extensions
     * @param list<Platform>|OptionDefault $platforms
     * @param array<string, RuleState>|OptionDefault $rules
     */
    private function assignParseAndLint(
        array|OptionDefault $extensions,
        HeadingIds|OptionDefault $headingIds,
        Includes|OptionDefault|null $includes,
        array|OptionDefault $platforms,
        array|OptionDefault $rules,
        bool|OptionDefault $upgrade,
    ): void {
        $this->extensions = $extensions === OptionDefault::Unset ? [] : $this->definitionsOf($extensions);
        $this->headingIds = $headingIds === OptionDefault::Unset ? HeadingIds::KeepCase : $headingIds;
        $this->includes = $includes === OptionDefault::Unset ? null : $includes;
        $this->platforms = $platforms === OptionDefault::Unset ? [] : $platforms;
        $this->rules = $rules === OptionDefault::Unset ? [] : $this->ruleStates($rules);
        $this->upgrade = $upgrade === OptionDefault::Unset ? false : $upgrade;
    }

    /**
     * @param array<string, string>|OptionDefault $symbols
     */
    private function assignRender(
        CodeBlockRenderer|Closure|OptionDefault|null $codeBlockRenderer,
        int|OptionDefault $headingShift,
        RenderMode|OptionDefault $mode,
        RenderProfile|OptionDefault $profile,
        bool|OptionDefault $rawHtml,
        Renderers|OptionDefault $renderers,
        bool|OptionDefault $roundtrip,
        bool|OptionDefault $sections,
        bool|OptionDefault $smartTypography,
        Social|OptionDefault|null $social,
        SoftBreak|OptionDefault $softBreak,
        bool|OptionDefault $sourceLines,
        array|OptionDefault $symbols,
        UrlPolicy|OptionDefault $urlPolicy,
        bool|OptionDefault $xrefDisplay,
        string|OptionDefault $idPrefix,
    ): void {
        $this->codeBlockRenderer = match (true) {
            $codeBlockRenderer instanceof Closure => new ClosureCodeBlockRenderer($codeBlockRenderer),
            $codeBlockRenderer === OptionDefault::Unset => null,
            default => $codeBlockRenderer,
        };
        $this->headingShift = $headingShift === OptionDefault::Unset ? 0 : $headingShift;
        $this->mode = $mode === OptionDefault::Unset ? RenderMode::Interactive : $mode;
        $this->profile = $profile === OptionDefault::Unset ? RenderProfile::Full : $profile;
        $this->rawHtml = $rawHtml === OptionDefault::Unset ? false : $rawHtml;
        $this->renderers = $renderers === OptionDefault::Unset ? new Renderers() : $renderers;
        $this->roundtrip = $roundtrip === OptionDefault::Unset ? false : $roundtrip;
        $this->sections = $sections === OptionDefault::Unset ? true : $sections;
        $this->smartTypography = $smartTypography === OptionDefault::Unset ? true : $smartTypography;
        $this->social = $social === OptionDefault::Unset ? null : $social;
        $this->softBreak = $softBreak === OptionDefault::Unset ? SoftBreak::Newline : $softBreak;
        $this->sourceLines = $sourceLines === OptionDefault::Unset ? false : $sourceLines;
        $this->symbols = $symbols === OptionDefault::Unset ? [] : $symbols;
        $this->urlPolicy = $urlPolicy === OptionDefault::Unset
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
            maxDepth: $this->selected(31) ? $this->maxDepth : OptionDefault::Unset,
        );
    }

    /**
     * The definitions of an `extensions` list: a provider (a bundle) and a standard extension name expand in place.
     *
     * @param list<ExtensionDefinition|ExtensionProvider|Name> $extensions
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return list<ExtensionDefinition>
     */
    private function definitionsOf(array $extensions): array
    {
        $out = [];
        foreach ($extensions as $item) {
            $items = $item instanceof Name ? $this->standard($item) : [$item];
            foreach ($items as $entry) {
                if ($entry instanceof ExtensionProvider) {
                    array_push($out, ...array_values($entry->definitions()));
                } elseif ($entry instanceof ExtensionDefinition) {
                    $out[] = $entry;
                } else {
                    // The list type is not checked at run time; the engine would read a string as a catalog name.
                    throw new CarveOptionError('extensions', 'an invalid extension registration');
                }
            }
        }

        return $out;
    }

    /**
     * The map type is not checked at run time; a boolean or a string state is refused here, not deep in the lint.
     *
     * @param array<array-key, object|scalar|null> $rules
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, RuleState>
     */
    private function ruleStates(array $rules): array
    {
        $out = [];
        foreach ($rules as $name => $state) {
            if (!$state instanceof RuleState) {
                throw new CarveOptionError('rules', 'a rule is on or off');
            }
            $out[(string)$name] = $state;
        }

        return $out;
    }

    /**
     * A standard extension by name; with a standard `carve.cite` renderer, citations take the renderer's mode.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<ExtensionDefinition|ExtensionProvider>
     */
    private function standard(Name $name): array
    {
        $renderer = $this->renderers->byName[Citations::CITE] ?? null;
        if ($name === Name::Citations && $renderer instanceof StandardRenderer) {
            return Citations::standardDefinitions(CitationMode::tryFrom($renderer->mode ?? '') ?? CitationMode::Numbered);
        }
        try {
            return [$name->create()];
        } catch (InvalidArgumentException $e) {
            throw new CarveOptionError('extensions', $e->getMessage());
        }
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Export\ExportLossCode;
use MarkupCarve\Carve\Extension\CitationMode;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Import\HtmlAlignmentClasses;
use MarkupCarve\Carve\Option\Adapter;
use MarkupCarve\Carve\Option\ClosureCodeBlockRenderer;
use MarkupCarve\Carve\Option\CodeBlockRenderer;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\OptionSelection;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\Rules;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;

/**
 * Named, immutable options from the pinned 0.2 options table (C2-H-137).
 * Engine services read it through the internal `OptionsConverter`.
 *
 * @phpstan-type LossCode \MarkupCarve\Carve\Diagnostics\DiagnosticCode|\MarkupCarve\Carve\Export\ExportLossCode
 * @phpstan-type ExtensionRegistration (\MarkupCarve\Carve\Extension\ExtensionDefinition|
 *     \MarkupCarve\Carve\Extension\ExtensionProvider|\MarkupCarve\Carve\Extension\Name)
 */
final readonly class Options extends OptionSelection
{
    public Adapter $adapter;

    public bool $alignTables;

    /**
     * Carve class names keyed by the HTML text alignment they replace.
     *
     * @var array<string, string>
     */
    public array $alignmentClasses;

    /**
     * C2-H-204: the render-loss codes left out of the loss record; an export also takes its own codes.
     *
     * @var list<LossCode>
     */
    public array $allowLosses;

    public ?CodeBlockRenderer $codeBlockRenderer;

    /**
     * @var list<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    public array $extensions;

    public HeadingIds $headingIds;

    public int $headingShift;

    public ?Includes $includes;

    public Labels $labels;

    public bool $listTable;

    public ?int $maxDepth;

    public int $maxLosses;

    public ?int $maxNodes;

    public RenderMode $mode;

    public bool $normalize;

    /**
     * @var list<\MarkupCarve\Carve\Option\Platform>
     */
    public array $platforms;

    public RenderProfile $profile;

    public bool $rawHtml;

    public Renderers $renderers;

    public bool $roundtrip;

    /**
     * @var array<string, \MarkupCarve\Carve\Option\RuleState>
     */
    public array $rules;

    public bool $sections;

    public bool $smartTypography;

    public ?Social $social;

    public SoftBreak $softBreak;

    public bool $sourceLines;

    public bool $strictLosses;

    /**
     * @var array<string, string>
     */
    public array $symbols;

    public bool $upgrade;

    public UrlPolicy $urlPolicy;

    public bool $xrefDisplay;

    public string $idPrefix;

    /**
     * @param \MarkupCarve\Carve\Option\Adapter|\MarkupCarve\Carve\Option\OptionDefault $adapter
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $alignTables
     * @param list<LossCode>|\MarkupCarve\Carve\Option\OptionDefault $allowLosses
     * @param \MarkupCarve\Carve\Option\CodeBlockRenderer|\Closure|\MarkupCarve\Carve\Option\OptionDefault|null $codeBlockRenderer
     * @param list<ExtensionRegistration>|\MarkupCarve\Carve\Option\OptionDefault $extensions
     * @param \MarkupCarve\Carve\Option\Includes|\MarkupCarve\Carve\Option\OptionDefault|null $includes
     * @param \MarkupCarve\Carve\Option\OptionDefault|int $headingShift
     * @param \MarkupCarve\Carve\Option\HeadingIds|\MarkupCarve\Carve\Option\OptionDefault $headingIds
     * @param \MarkupCarve\Carve\Option\Labels|\MarkupCarve\Carve\Option\OptionDefault $labels
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $normalize
     * @param \MarkupCarve\Carve\Option\RenderMode|\MarkupCarve\Carve\Option\OptionDefault $mode
     * @param \MarkupCarve\Carve\Option\OptionDefault|int|null $maxNodes
     * @param \MarkupCarve\Carve\Option\OptionDefault|int $maxLosses
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $listTable
     * @param list<\MarkupCarve\Carve\Option\Platform>|\MarkupCarve\Carve\Option\OptionDefault $platforms
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $roundtrip
     * @param \MarkupCarve\Carve\Option\Renderers|\MarkupCarve\Carve\Option\OptionDefault $renderers
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $rawHtml
     * @param \MarkupCarve\Carve\Option\RenderProfile|\MarkupCarve\Carve\Option\OptionDefault $profile
     * @param \MarkupCarve\Carve\Option\Rules|\MarkupCarve\Carve\Option\OptionDefault|array<\MarkupCarve\Carve\Option\RuleState> $rules
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $strictLosses
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $sourceLines
     * @param \MarkupCarve\Carve\Option\SoftBreak|\MarkupCarve\Carve\Option\OptionDefault $softBreak
     * @param \MarkupCarve\Carve\Option\Social|\MarkupCarve\Carve\Option\OptionDefault|null $social
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $smartTypography
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $sections
     * @param \MarkupCarve\Carve\Option\OptionDefault|array<string, string> $symbols
     * @param \MarkupCarve\Carve\Option\OptionDefault|int|null $maxDepth
     * @param \MarkupCarve\Carve\Option\OptionDefault|string $idPrefix
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $xrefDisplay
     * @param \MarkupCarve\Carve\Option\UrlPolicy|\MarkupCarve\Carve\Option\OptionDefault $urlPolicy
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $upgrade
     * @param \MarkupCarve\Carve\Option\OptionDefault|array<string, string> $alignmentClasses
     */
    public function __construct(
        Adapter|OptionDefault $adapter = OptionDefault::Unset,
        OptionDefault|bool $alignTables = OptionDefault::Unset,
        OptionDefault|array $allowLosses = OptionDefault::Unset,
        CodeBlockRenderer|Closure|OptionDefault|null $codeBlockRenderer = OptionDefault::Unset,
        OptionDefault|array $extensions = OptionDefault::Unset,
        HeadingIds|OptionDefault $headingIds = OptionDefault::Unset,
        OptionDefault|int $headingShift = OptionDefault::Unset,
        Includes|OptionDefault|null $includes = OptionDefault::Unset,
        Labels|OptionDefault $labels = OptionDefault::Unset,
        OptionDefault|bool $listTable = OptionDefault::Unset,
        OptionDefault|int $maxLosses = OptionDefault::Unset,
        OptionDefault|int|null $maxNodes = OptionDefault::Unset,
        RenderMode|OptionDefault $mode = OptionDefault::Unset,
        OptionDefault|bool $normalize = OptionDefault::Unset,
        OptionDefault|array $platforms = OptionDefault::Unset,
        RenderProfile|OptionDefault $profile = OptionDefault::Unset,
        OptionDefault|bool $rawHtml = OptionDefault::Unset,
        Renderers|OptionDefault $renderers = OptionDefault::Unset,
        OptionDefault|bool $roundtrip = OptionDefault::Unset,
        OptionDefault|Rules|array $rules = OptionDefault::Unset,
        OptionDefault|bool $sections = OptionDefault::Unset,
        OptionDefault|bool $smartTypography = OptionDefault::Unset,
        Social|OptionDefault|null $social = OptionDefault::Unset,
        SoftBreak|OptionDefault $softBreak = OptionDefault::Unset,
        OptionDefault|bool $sourceLines = OptionDefault::Unset,
        OptionDefault|bool $strictLosses = OptionDefault::Unset,
        OptionDefault|array $symbols = OptionDefault::Unset,
        OptionDefault|bool $upgrade = OptionDefault::Unset,
        UrlPolicy|OptionDefault $urlPolicy = OptionDefault::Unset,
        OptionDefault|bool $xrefDisplay = OptionDefault::Unset,
        OptionDefault|string $idPrefix = OptionDefault::Unset,
        OptionDefault|int|null $maxDepth = OptionDefault::Unset,
        OptionDefault|array $alignmentClasses = OptionDefault::Unset,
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
            $alignmentClasses,
        );
        $this->assignRender(
            $codeBlockRenderer,
            $headingShift,
            $mode,
            $profile,
            $rawHtml,
            $renderers,
            $roundtrip,
            $sections,
            $smartTypography,
            $social,
            $softBreak,
            $sourceLines,
            $symbols,
            $urlPolicy,
            $xrefDisplay,
            $idPrefix,
        );
        $this->assignParseAndLint($extensions, $headingIds, $includes, $platforms, $rules, $upgrade);
        $mask = 0;
        foreach (func_get_args() as $index => $value) {
            if ($value !== OptionDefault::Unset) {
                $mask |= 1 << $index;
            }
        }
        parent::__construct($mask);
        (new OptionsConverter($this))->validate();
    }

    /**
     * @param \MarkupCarve\Carve\Option\Adapter|\MarkupCarve\Carve\Option\OptionDefault $adapter
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $alignTables
     * @param list<LossCode>|\MarkupCarve\Carve\Option\OptionDefault $allowLosses
     * @param \MarkupCarve\Carve\Option\Labels|\MarkupCarve\Carve\Option\OptionDefault $labels
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $strictLosses
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $normalize
     * @param \MarkupCarve\Carve\Option\OptionDefault|int|null $maxDepth
     * @param \MarkupCarve\Carve\Option\OptionDefault|int|null $maxNodes
     * @param \MarkupCarve\Carve\Option\OptionDefault|int $maxLosses
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $listTable
     * @param \MarkupCarve\Carve\Option\OptionDefault|array<string, string> $alignmentClasses
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function assignImportAndFormat(
        Adapter|OptionDefault $adapter,
        OptionDefault|bool $alignTables,
        OptionDefault|array $allowLosses,
        Labels|OptionDefault $labels,
        OptionDefault|bool $listTable,
        OptionDefault|int $maxLosses,
        OptionDefault|int|null $maxNodes,
        OptionDefault|int|null $maxDepth,
        OptionDefault|bool $normalize,
        OptionDefault|bool $strictLosses,
        OptionDefault|array $alignmentClasses,
    ): void {
        $this->adapter = $adapter === OptionDefault::Unset ? Adapter::Generic : $adapter;
        $this->alignTables = $alignTables === OptionDefault::Unset ? false : $alignTables;
        $this->allowLosses = $allowLosses === OptionDefault::Unset ? [] : $this->lossCodes($allowLosses);
        $this->labels = $labels === OptionDefault::Unset ? new Labels() : $labels;
        $this->listTable = $listTable === OptionDefault::Unset ? false : $listTable;
        $this->maxLosses = $maxLosses === OptionDefault::Unset ? 100 : $maxLosses;
        $this->maxNodes = $maxNodes === OptionDefault::Unset ? null : $maxNodes;
        $this->maxDepth = $maxDepth === OptionDefault::Unset ? null : $maxDepth;
        $this->normalize = $normalize === OptionDefault::Unset ? false : $normalize;
        $this->strictLosses = $strictLosses === OptionDefault::Unset ? false : $strictLosses;
        $this->alignmentClasses = $alignmentClasses === OptionDefault::Unset ? [] : $alignmentClasses;
        if ($alignmentClasses !== OptionDefault::Unset) {
            $alignmentInput = ['alignmentClasses' => $this->alignmentClasses];
            (new HtmlAlignmentClasses())->take($alignmentInput);
        }
        if ($this->maxNodes !== null && $this->maxNodes < 0) {
            throw new CarveOptionError('maxNodes', 'not a count');
        }
        if ($this->maxDepth !== null && $this->maxDepth < 0) {
            throw new CarveOptionError('maxDepth', 'not a count');
        }
    }

    /**
     * @param list<ExtensionRegistration>|\MarkupCarve\Carve\Option\OptionDefault $extensions
     * @param \MarkupCarve\Carve\Option\Includes|\MarkupCarve\Carve\Option\OptionDefault|null $includes
     * @param \MarkupCarve\Carve\Option\HeadingIds|\MarkupCarve\Carve\Option\OptionDefault $headingIds
     * @param list<\MarkupCarve\Carve\Option\Platform>|\MarkupCarve\Carve\Option\OptionDefault $platforms
     * @param \MarkupCarve\Carve\Option\Rules|\MarkupCarve\Carve\Option\OptionDefault|array<\MarkupCarve\Carve\Option\RuleState> $rules
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $upgrade
     */
    private function assignParseAndLint(
        OptionDefault|array $extensions,
        HeadingIds|OptionDefault $headingIds,
        Includes|OptionDefault|null $includes,
        OptionDefault|array $platforms,
        OptionDefault|Rules|array $rules,
        OptionDefault|bool $upgrade,
    ): void {
        $this->extensions = $extensions === OptionDefault::Unset ? [] : $this->definitionsOf($extensions);
        $this->headingIds = $headingIds === OptionDefault::Unset ? HeadingIds::KeepCase : $headingIds;
        $this->includes = $includes === OptionDefault::Unset ? null : $includes;
        $this->platforms = $platforms === OptionDefault::Unset ? [] : $this->platformList($platforms);
        $this->rules = $rules === OptionDefault::Unset ? [] : $this->ruleStates($rules instanceof Rules ? $rules->byId : $rules);
        $this->upgrade = $upgrade === OptionDefault::Unset ? false : $upgrade;
    }

    /**
     * @param \MarkupCarve\Carve\Option\CodeBlockRenderer|\Closure|\MarkupCarve\Carve\Option\OptionDefault|null $codeBlockRenderer
     * @param \MarkupCarve\Carve\Option\OptionDefault|int $headingShift
     * @param \MarkupCarve\Carve\Option\RenderMode|\MarkupCarve\Carve\Option\OptionDefault $mode
     * @param \MarkupCarve\Carve\Option\RenderProfile|\MarkupCarve\Carve\Option\OptionDefault $profile
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $rawHtml
     * @param \MarkupCarve\Carve\Option\Renderers|\MarkupCarve\Carve\Option\OptionDefault $renderers
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $roundtrip
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $sections
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $smartTypography
     * @param \MarkupCarve\Carve\Option\Social|\MarkupCarve\Carve\Option\OptionDefault|null $social
     * @param \MarkupCarve\Carve\Option\SoftBreak|\MarkupCarve\Carve\Option\OptionDefault $softBreak
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $sourceLines
     * @param \MarkupCarve\Carve\Option\OptionDefault|array<string, string> $symbols
     * @param \MarkupCarve\Carve\Option\OptionDefault|string $idPrefix
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $xrefDisplay
     * @param \MarkupCarve\Carve\Option\UrlPolicy|\MarkupCarve\Carve\Option\OptionDefault $urlPolicy
     */
    private function assignRender(
        CodeBlockRenderer|Closure|OptionDefault|null $codeBlockRenderer,
        OptionDefault|int $headingShift,
        RenderMode|OptionDefault $mode,
        RenderProfile|OptionDefault $profile,
        OptionDefault|bool $rawHtml,
        Renderers|OptionDefault $renderers,
        OptionDefault|bool $roundtrip,
        OptionDefault|bool $sections,
        OptionDefault|bool $smartTypography,
        Social|OptionDefault|null $social,
        SoftBreak|OptionDefault $softBreak,
        OptionDefault|bool $sourceLines,
        OptionDefault|array $symbols,
        UrlPolicy|OptionDefault $urlPolicy,
        OptionDefault|bool $xrefDisplay,
        OptionDefault|string $idPrefix,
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
        $this->assignRenderStyle(
            $smartTypography,
            $social,
            $softBreak,
            $sourceLines,
            $symbols,
            $urlPolicy,
            $xrefDisplay,
            $idPrefix,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $smartTypography
     * @param \MarkupCarve\Carve\Option\Social|\MarkupCarve\Carve\Option\OptionDefault|null $social
     * @param \MarkupCarve\Carve\Option\SoftBreak|\MarkupCarve\Carve\Option\OptionDefault $softBreak
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $sourceLines
@param \MarkupCarve\Carve\Option\OptionDefault|array<string, string> $symbols
     * @param \MarkupCarve\Carve\Option\OptionDefault|string $idPrefix
     * @param \MarkupCarve\Carve\Option\OptionDefault|bool $xrefDisplay
     * @param \MarkupCarve\Carve\Option\UrlPolicy|\MarkupCarve\Carve\Option\OptionDefault $urlPolicy
     */
    private function assignRenderStyle(
        OptionDefault|bool $smartTypography,
        Social|OptionDefault|null $social,
        SoftBreak|OptionDefault $softBreak,
        OptionDefault|bool $sourceLines,
        OptionDefault|array $symbols,
        UrlPolicy|OptionDefault $urlPolicy,
        OptionDefault|bool $xrefDisplay,
        OptionDefault|string $idPrefix,
    ): void {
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
            adapter: $this->copyAdapter(),
            alignTables: $this->copyAlignTables(),
            allowLosses: $this->copyAllowLosses(),
            codeBlockRenderer: $this->copyCodeBlockRenderer(),
            extensions: $this->copyExtensions(),
            headingIds: $this->copyHeadingIds(),
            headingShift: $headingShift ?? ($this->copyHeadingShift()),
            includes: $this->copyIncludes(),
            labels: $this->copyLabels(),
            listTable: $this->copyListTable(),
            maxLosses: $this->copyMaxLosses(),
            maxNodes: $this->copyMaxNodes(),
            mode: $this->copyMode(),
            normalize: $this->copyNormalize(),
            platforms: $this->copyPlatforms(),
            profile: $profile ?? ($this->copyProfile()),
            rawHtml: $rawHtml ?? ($this->copyRawHtml()),
            renderers: $this->copyRenderers(),
            roundtrip: $this->copyRoundtrip(),
            rules: $this->copyRules(),
            sections: $this->copySections(),
            smartTypography: $this->copySmartTypography(),
            social: $this->copySocial(),
            softBreak: $this->copySoftBreak(),
            sourceLines: $this->copySourceLines(),
            strictLosses: $this->copyStrictLosses(),
            symbols: $this->copySymbols(),
            upgrade: $this->copyUpgrade(),
            urlPolicy: $this->copyUrlPolicy(),
            xrefDisplay: $this->copyXrefDisplay(),
            idPrefix: $this->copyIdPrefix(),
            maxDepth: $this->copyMaxDepth(),
            alignmentClasses: $this->copyAlignmentClasses(),
        );
    }

    private function copyAdapter(): Adapter|OptionDefault
    {
        return $this->selected(0) ? $this->adapter : OptionDefault::Unset;
    }

    private function copyAlignTables(): OptionDefault|bool
    {
        return $this->selected(1) ? $this->alignTables : OptionDefault::Unset;
    }

    /**
     * @return list<LossCode>|\MarkupCarve\Carve\Option\OptionDefault
     */
    private function copyAllowLosses(): OptionDefault|array
    {
        return $this->selected(2) ? $this->allowLosses : OptionDefault::Unset;
    }

    private function copyCodeBlockRenderer(): CodeBlockRenderer|OptionDefault|null
    {
        return $this->selected(3) ? $this->codeBlockRenderer : OptionDefault::Unset;
    }

    /**
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition>|\MarkupCarve\Carve\Option\OptionDefault
     */
    private function copyExtensions(): OptionDefault|array
    {
        return $this->selected(4) ? $this->extensions : OptionDefault::Unset;
    }

    private function copyHeadingIds(): HeadingIds|OptionDefault
    {
        return $this->selected(5) ? $this->headingIds : OptionDefault::Unset;
    }

    private function copyHeadingShift(): OptionDefault|int
    {
        return $this->selected(6) ? $this->headingShift : OptionDefault::Unset;
    }

    private function copyIncludes(): Includes|OptionDefault|null
    {
        return $this->selected(7) ? $this->includes : OptionDefault::Unset;
    }

    private function copyLabels(): Labels|OptionDefault
    {
        return $this->selected(8) ? $this->labels : OptionDefault::Unset;
    }

    private function copyListTable(): OptionDefault|bool
    {
        return $this->selected(9) ? $this->listTable : OptionDefault::Unset;
    }

    private function copyMaxLosses(): OptionDefault|int
    {
        return $this->selected(10) ? $this->maxLosses : OptionDefault::Unset;
    }

    private function copyMaxNodes(): OptionDefault|int|null
    {
        return $this->selected(11) ? $this->maxNodes : OptionDefault::Unset;
    }

    private function copyMode(): RenderMode|OptionDefault
    {
        return $this->selected(12) ? $this->mode : OptionDefault::Unset;
    }

    private function copyNormalize(): OptionDefault|bool
    {
        return $this->selected(13) ? $this->normalize : OptionDefault::Unset;
    }

    /**
     * @return list<\MarkupCarve\Carve\Option\Platform>|\MarkupCarve\Carve\Option\OptionDefault
     */
    private function copyPlatforms(): OptionDefault|array
    {
        return $this->selected(14) ? $this->platforms : OptionDefault::Unset;
    }

    private function copyProfile(): RenderProfile|OptionDefault
    {
        return $this->selected(15) ? $this->profile : OptionDefault::Unset;
    }

    private function copyRawHtml(): OptionDefault|bool
    {
        return $this->selected(16) ? $this->rawHtml : OptionDefault::Unset;
    }

    private function copyRenderers(): Renderers|OptionDefault
    {
        return $this->selected(17) ? $this->renderers : OptionDefault::Unset;
    }

    private function copyRoundtrip(): OptionDefault|bool
    {
        return $this->selected(18) ? $this->roundtrip : OptionDefault::Unset;
    }

    /**
     * @return \MarkupCarve\Carve\Option\OptionDefault|array<string, \MarkupCarve\Carve\Option\RuleState>
     */
    private function copyRules(): OptionDefault|array
    {
        return $this->selected(19) ? $this->rules : OptionDefault::Unset;
    }

    private function copySections(): OptionDefault|bool
    {
        return $this->selected(20) ? $this->sections : OptionDefault::Unset;
    }

    private function copySmartTypography(): OptionDefault|bool
    {
        return $this->selected(21) ? $this->smartTypography : OptionDefault::Unset;
    }

    private function copySocial(): Social|OptionDefault|null
    {
        return $this->selected(22) ? $this->social : OptionDefault::Unset;
    }

    private function copySoftBreak(): SoftBreak|OptionDefault
    {
        return $this->selected(23) ? $this->softBreak : OptionDefault::Unset;
    }

    private function copySourceLines(): OptionDefault|bool
    {
        return $this->selected(24) ? $this->sourceLines : OptionDefault::Unset;
    }

    private function copyStrictLosses(): OptionDefault|bool
    {
        return $this->selected(25) ? $this->strictLosses : OptionDefault::Unset;
    }

    /**
     * @return \MarkupCarve\Carve\Option\OptionDefault|array<string, string>
     */
    private function copySymbols(): OptionDefault|array
    {
        return $this->selected(26) ? $this->symbols : OptionDefault::Unset;
    }

    private function copyUpgrade(): OptionDefault|bool
    {
        return $this->selected(27) ? $this->upgrade : OptionDefault::Unset;
    }

    private function copyUrlPolicy(): UrlPolicy|OptionDefault
    {
        return $this->selected(28) ? $this->urlPolicy : OptionDefault::Unset;
    }

    private function copyXrefDisplay(): OptionDefault|bool
    {
        return $this->selected(29) ? $this->xrefDisplay : OptionDefault::Unset;
    }

    private function copyIdPrefix(): OptionDefault|string
    {
        return $this->selected(30) ? $this->idPrefix : OptionDefault::Unset;
    }

    private function copyMaxDepth(): OptionDefault|int|null
    {
        return $this->selected(31) ? $this->maxDepth : OptionDefault::Unset;
    }

    /**
     * Return the selected mapping or its unset marker.
     *
     * @return \MarkupCarve\Carve\Option\OptionDefault|array<string, string>
     */
    private function copyAlignmentClasses(): OptionDefault|array
    {
        return $this->selected(32) ? $this->alignmentClasses : OptionDefault::Unset;
    }

    /**
     * The definitions of an `extensions` list: a provider (a bundle) and a standard extension name expand in place.
     *
     * @param list<ExtensionRegistration> $extensions
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition>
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
     * @return array<string, \MarkupCarve\Carve\Option\RuleState>
     */
    private function ruleStates(array $rules): array
    {
        $out = [];
        foreach ($rules as $name => $state) {
            if (!$state instanceof RuleState) {
                throw new CarveOptionError('rules', 'a rule is on or off');
            }
            if (!isset(Tables::LINT_CATALOG[$name])) {
                throw new CarveOptionError('rules', 'invalid rule ' . $name);
            }
            $out[(string)$name] = $state;
        }

        return $out;
    }

    /**
     * The list type is not checked at run time.
     *
     * @param array<\MarkupCarve\Carve\Option\Platform|string> $platforms
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return list<\MarkupCarve\Carve\Option\Platform>
     */
    private function platformList(array $platforms): array
    {
        $out = [];
        foreach ($platforms as $platform) {
            $out[] = $platform instanceof Platform ? $platform : throw new CarveOptionError('platforms', 'not a list of platforms');
        }

        return $out;
    }

    /**
     * The list type is not checked at run time; only a render-loss code can be allowed (C2-H-204), or an export's own
     * code, which the stages other than the exports refuse (C2-T-027).
     *
     * @param array<array-key, object|scalar|null> $codes
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return list<LossCode>
     */
    private function lossCodes(array $codes): array
    {
        $out = [];
        foreach ($codes as $code) {
            $renderLoss = $code instanceof DiagnosticCode
                && (Tables::DIAGNOSTICS[$code->value][1] ?? null) === Channel::RenderLoss->value;
            if (!$renderLoss && !$code instanceof ExportLossCode) {
                throw new CarveOptionError('allowLosses', 'a render-loss DiagnosticCode or an ExportLossCode is expected');
            }
            $out[] = $code;
        }

        return $out;
    }

    /**
     * A standard extension by name; with a standard `carve.cite` renderer, citations run their transform on the
     * definition, as the catalog row does (C2-X-058).
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider>
     */
    private function standard(Name $name): array
    {
        $renderer = $this->renderers->byName[Citations::CITE] ?? null;
        if ($name === Name::Citations && $renderer instanceof StandardRenderer) {
            return Citations::standardDefinitions(CitationMode::Numbered);
        }
        try {
            return [$name->create()];
        } catch (InvalidArgumentException $e) {
            throw new CarveOptionError('extensions', $e->getMessage());
        }
    }
}

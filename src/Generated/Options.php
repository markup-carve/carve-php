<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use Closure;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\Platform;
use MarkupCarve\Carve\Generated\Option\RenderMode;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\RuleState;
use MarkupCarve\Carve\Generated\Option\Social;
use MarkupCarve\Carve\Generated\Option\SoftBreak;
use MarkupCarve\Carve\Generated\Option\UrlPolicy;
use MarkupCarve\Carve\Options as LegacyOptions;
use MarkupCarve\Carve\OptionError;

/**
 * Named, immutable options from the pinned 0.2 options table (C2-H-137).
 * The legacy adapter still owns runtime calls until the typed facade stage.
 *
 * @internal
 */
final readonly class Options
{
    public Adapter $adapter;

    public HeadingIds $headingIds;

    public RenderMode $mode;

    public RenderProfile $profile;

    public SoftBreak $softBreak;

    /** @var array<string, string> */
    public array $labels;

    public UrlPolicy $urlPolicy;

    public Renderers $renderers;

    /**
     * @param list<string> $allowLosses
     * @param list<ExtensionDefinition|string> $extensions
     * @param array<string, string>|null $labels
     * @param list<Platform> $platforms
     * @param array<string, RuleState|bool> $rules
     * @param array<string, string> $symbols
     */
    public function __construct(
        Adapter|string $adapter = Adapter::Generic,
        public bool $alignTables = false,
        public array $allowLosses = [],
        public ?Closure $codeBlockRenderer = null,
        public array $extensions = [],
        HeadingIds|string $headingIds = HeadingIds::KeepCase,
        public int $headingShift = 0,
        public ?Includes $includes = null,
        ?array $labels = null,
        public bool $listTable = false,
        public int $maxLosses = 100,
        public ?int $maxNodes = null,
        RenderMode|string $mode = RenderMode::Interactive,
        public bool $normalize = false,
        public array $platforms = [],
        RenderProfile|string $profile = RenderProfile::Full,
        public bool $rawHtml = false,
        ?Renderers $renderers = null,
        public bool $roundtrip = false,
        public array $rules = [],
        public bool $sections = true,
        public bool $smartTypography = true,
        public ?Social $social = null,
        SoftBreak|string $softBreak = SoftBreak::Newline,
        public bool $sourceLines = false,
        public bool $strictLosses = false,
        public array $symbols = [],
        public bool $upgrade = false,
        ?UrlPolicy $urlPolicy = null,
        public bool $xrefDisplay = false,
        public string $idPrefix = '',
    ) {
        $this->adapter = $adapter instanceof Adapter ? $adapter
            : Adapter::from(LegacyOptions::from(['adapter' => $adapter])->adapter);
        $this->headingIds = $headingIds instanceof HeadingIds ? $headingIds
            : HeadingIds::from(LegacyOptions::from(['headingIds' => $headingIds])->headingIds);
        $this->mode = $mode instanceof RenderMode ? $mode
            : RenderMode::from(LegacyOptions::from(['mode' => $mode])->mode);
        $this->profile = $profile instanceof RenderProfile ? $profile
            : RenderProfile::from(LegacyOptions::from(['profile' => $profile])->profile);
        $this->softBreak = $softBreak instanceof SoftBreak ? $softBreak
            : SoftBreak::from(LegacyOptions::from(['softBreak' => $softBreak])->softBreak);
        $this->labels = $labels ?? Tables::OPTIONS['labels']['default'];
        $this->urlPolicy = $urlPolicy ?? new UrlPolicy(deny: Tables::OPTIONS['urlPolicy']['default']['deny']);
        $this->renderers = $renderers ?? new Renderers();
        if ($this->maxNodes !== null && $this->maxNodes < 0) {
            throw new OptionError('option maxNodes: not a count');
        }
        $this->toInternal();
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
            adapter: $this->adapter,
            alignTables: $this->alignTables,
            allowLosses: $this->allowLosses,
            codeBlockRenderer: $this->codeBlockRenderer,
            extensions: $this->extensions,
            headingIds: $this->headingIds,
            headingShift: $headingShift ?? $this->headingShift,
            includes: $this->includes,
            labels: $this->labels,
            listTable: $this->listTable,
            maxLosses: $this->maxLosses,
            maxNodes: $this->maxNodes,
            mode: $this->mode,
            normalize: $this->normalize,
            platforms: $this->platforms,
            profile: $profile ?? $this->profile,
            rawHtml: $rawHtml ?? $this->rawHtml,
            renderers: $this->renderers,
            roundtrip: $this->roundtrip,
            rules: $this->rules,
            sections: $this->sections,
            smartTypography: $this->smartTypography,
            social: $this->social,
            softBreak: $this->softBreak,
            sourceLines: $this->sourceLines,
            strictLosses: $this->strictLosses,
            symbols: $this->symbols,
            upgrade: $this->upgrade,
            urlPolicy: $this->urlPolicy,
            xrefDisplay: $this->xrefDisplay,
            idPrefix: $this->idPrefix,
        );
    }

    /**
     * The private array facade adapter is the existing validator; it preserves OptionError text and paths.
     * A later stage replaces this boundary after switching the public facade.
     *
     */
    public function toInternal(): LegacyOptions
    {
        $input = [
            'adapter' => $this->adapter->value,
            'alignTables' => $this->alignTables,
            'allowLosses' => $this->allowLosses,
            'codeBlockRenderer' => $this->codeBlockRenderer,
            'extensions' => $this->extensions,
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

        return LegacyOptions::from($input);
    }
}

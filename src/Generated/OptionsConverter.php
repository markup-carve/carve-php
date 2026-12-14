<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use Closure;
use LogicException;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Export\ExportLossCode;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\EngineOptions as LegacyOptions;

/**
 * The engine forms of one public `Options`: the validated engine options, per-stage checks and the array forms the
 * importer, formatter and exporters still read.
 *
 * @internal
 */
final readonly class OptionsConverter
{
    /** @var list<string> Constructor order of `Options`, which is the presence-bit order. */
    private const OPTION_NAMES = [
        'adapter', 'alignTables', 'allowLosses', 'codeBlockRenderer', 'extensions', 'headingIds',
        'headingShift', 'includes', 'labels', 'listTable', 'maxLosses', 'maxNodes', 'mode',
        'normalize', 'platforms', 'profile', 'rawHtml', 'renderers', 'roundtrip', 'rules',
        'sections', 'smartTypography', 'social', 'softBreak', 'sourceLines', 'strictLosses',
        'symbols', 'upgrade', 'urlPolicy', 'xrefDisplay', 'idPrefix', 'maxDepth', 'alignmentClasses',
    ];

    private const ALIGN_TABLES = 1;

    private const EXTENSIONS = 4;

    private const NORMALIZE = 13;

    private const ALIGNMENT_CLASSES = 32;

    public function __construct(private ?Options $options)
    {
    }

    /**
     * The existing validator keeps CarveOptionError text and paths.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function validate(): void
    {
        $options = $this->options();
        $input = $this->legacyArray($options);
        // An export's own loss code is checked by the export that reads it; the other stages refuse it (carve-php#7425).
        $input['allowLosses'] = [];
        foreach ($options->allowLosses as $code) {
            if ($code instanceof DiagnosticCode) {
                $input['allowLosses'][] = $code->value;
            }
        }
        LegacyOptions::from($input);
    }

    /**
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function toInternal(): LegacyOptions
    {
        $options = $this->options();
        foreach (['maxNodes' => $options->maxNodes, 'maxDepth' => $options->maxDepth] as $name => $budget) {
            if ($budget !== null) {
                throw new CarveOptionError($name, 'HTML only', OptionErrorReason::UnreadOption);
            }
        }
        if ($options->alignmentClasses !== []) {
            throw new CarveOptionError('alignmentClasses', 'HTML only', OptionErrorReason::UnreadOption);
        }

        return LegacyOptions::from($this->legacyArray($options));
    }

    /**
     * Validates explicitly supplied options against the operation's stages.
     *
     * @param list<string> $stages
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function toInternalFor(array $stages): LegacyOptions
    {
        $this->assertFor($stages);

        return $this->toInternal();
    }

    /**
     * Checks the named options before a call consumes them.
     *
     * @param list<string> $stages
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function assertFor(array $stages): void
    {
        $mask = $this->mask();
        foreach (self::OPTION_NAMES as $index => $name) {
            if (($mask & (1 << $index)) === 0) {
                continue;
            }
            $reads = Tables::OPTIONS[$name]['readBy'];
            if (array_intersect((array)$reads, $stages) === []) {
                throw new CarveOptionError($name, 'not read by this call', OptionErrorReason::UnreadOption);
            }
        }
    }

    /**
     * Whether no caller option was explicitly selected.
     */
    public function isUnselected(): bool
    {
        return $this->mask() === 0;
    }

    /**
     * The HTML importer consumes maxNodes and maxDepth before validating ordinary options.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{adapter: string, rawHtml: bool, labels: array<string, string>, listTable: bool,
     *     strictLosses: bool, allowLosses: list<string>, maxLosses: int, alignmentClasses?: array<string, string>,
     *     maxNodes?: int, maxDepth?: int}
     */
    public function toHtmlImportArray(): array
    {
        $options = $this->options();
        $this->assertFor(['import']);
        $input = [
            'adapter' => $options->adapter->value,
            'rawHtml' => $options->rawHtml,
            'labels' => (new OptionArrays())->labels($options->labels),
            'listTable' => $options->listTable,
            'strictLosses' => $options->strictLosses,
            'allowLosses' => array_map(static fn (DiagnosticCode|ExportLossCode $code): string => $code->value, $options->allowLosses),
            'maxLosses' => $options->maxLosses,
        ];
        if (($this->mask() & (1 << self::ALIGNMENT_CLASSES)) !== 0) {
            $input['alignmentClasses'] = $options->alignmentClasses;
        }
        if ($options->maxNodes !== null) {
            $input['maxNodes'] = $options->maxNodes;
        }
        if ($options->maxDepth !== null) {
            $input['maxDepth'] = $options->maxDepth;
        }

        return $input;
    }

    /**
     * The normative and PHP-only import switches together.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, bool|int|string|list<string>|array<string, string>>
     */
    public function toDocumentImportArray(?PhpImport $host): array
    {
        if ($host !== null && $host->from !== ImportFormat::Html
            && ($this->mask() & (1 << self::ALIGNMENT_CLASSES)) !== 0) {
            throw new CarveOptionError('alignmentClasses', 'HTML only', OptionErrorReason::UnreadOption);
        }

        return array_merge($this->toHtmlImportArray(), $host === null ? [] : (new OptionArrays())->phpImport($host));
    }

    /**
     * The formatter's options until its service takes typed options; none for no options.
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{alignTables?: bool, normalize?: bool, extensions?: list<ExtensionDefinition>}
     */
    public function toFormatArray(): array
    {
        $options = $this->options;
        if ($options === null) {
            return [];
        }
        $this->assertFor(['format']);
        $mask = $this->mask();
        $input = [];
        if (($mask & (1 << self::ALIGN_TABLES)) !== 0) {
            $input['alignTables'] = $options->alignTables;
        }
        if (($mask & (1 << self::NORMALIZE)) !== 0) {
            $input['normalize'] = $options->normalize;
        }
        if (($mask & (1 << self::EXTENSIONS)) !== 0) {
            $input['extensions'] = $options->extensions;
        }

        return $input;
    }

    /**
     * The explicitly selected options in the engine's array form, for engine services that still read arrays; none
     * for no options.
     *
     * @return array<string, mixed>
     */
    public function toSelectedArray(): array
    {
        $options = $this->options;
        if ($options === null) {
            return [];
        }
        $all = $this->legacyArray($options);
        $all['maxNodes'] = $options->maxNodes;
        $all['maxDepth'] = $options->maxDepth;
        $all['alignmentClasses'] = $options->alignmentClasses;
        $mask = $this->mask();
        $out = [];
        foreach (self::OPTION_NAMES as $index => $name) {
            if (($mask & (1 << $index)) !== 0 && array_key_exists($name, $all)) {
                $out[$name] = $all[$name];
            }
        }

        return $out;
    }

    /**
     * @throws \LogicException
     */
    private function options(): Options
    {
        return $this->options ?? throw new LogicException('This conversion needs options.');
    }

    private function mask(): int
    {
        if ($this->options === null) {
            return 0;
        }
        // OptionSelection keeps the presence bits protected, so the public class shows only option values.
        $read = Closure::bind(static fn (Options $o): int => $o->selectionMask(), null, Options::class);

        return $read($this->options);
    }

    /**
     * @return array<string, mixed>
     */
    private function legacyArray(Options $o): array
    {
        $input = [
            'adapter' => $o->adapter->value,
            'alignTables' => $o->alignTables,
            'allowLosses' => array_map(static fn (DiagnosticCode|ExportLossCode $code): string => $code->value, $o->allowLosses),
            'codeBlockRenderer' => $o->codeBlockRenderer === null ? null : $o->codeBlockRenderer->render(...),
            'extensions' => $o->extensions,
            'headingIds' => $o->headingIds->value,
            'headingShift' => $o->headingShift,
            'labels' => (new OptionArrays())->labels($o->labels),
            'listTable' => $o->listTable,
            'maxLosses' => $o->maxLosses,
            'mode' => $o->mode->value,
            'normalize' => $o->normalize,
            'platforms' => array_map(static fn (Platform $platform): string => $platform->value, $o->platforms),
            'profile' => $o->profile->value,
            'rawHtml' => $o->rawHtml,
            'renderers' => (new OptionArrays())->renderers($o->renderers),
            'roundtrip' => $o->roundtrip,
            'rules' => array_map(static fn (RuleState $state): string => $state->value, $o->rules),
            'sections' => $o->sections,
            'smartTypography' => $o->smartTypography,
            'softBreak' => $o->softBreak->value,
            'sourceLines' => $o->sourceLines,
            'strictLosses' => $o->strictLosses,
            'symbols' => (object)$o->symbols,
            'upgrade' => $o->upgrade,
            'urlPolicy' => (new OptionArrays())->urlPolicy($o->urlPolicy),
            'xrefDisplay' => $o->xrefDisplay,
            'idPrefix' => $o->idPrefix,
        ];
        if ($o->includes !== null) {
            $input['includes'] = (new OptionArrays())->includes($o->includes);
        }
        if ($o->social !== null) {
            $input['social'] = (new OptionArrays())->social($o->social);
        }

        return $input;
    }
}

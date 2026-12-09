<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\ExportOptionNames;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\RegisteredTransforms;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * C2-T-074, C2-T-075: the table preservation report, alone or with the render of the same tree.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class TablePreservation
{
    /**
     * @var int
     */
    private const DEFAULT_MAX = 100;

    public readonly TableTarget $target;

    private readonly int $max;

    private readonly bool $strict;

    /**
     * The options of the target renderer, without the assessment options.
     *
     * @var array<string, DecodedValue>
     */
    public readonly array $renderOptions;

    private readonly Options $settings;

    /**
     * @param \MarkupCarve\Carve\Preservation\TableTarget|string $target
     * @param array<string, DecodedValue> $options The array form of `$typed` and `$run`.
     * @param \MarkupCarve\Carve\Generated\Options|null $typed The options of the target renderer.
     * @param \MarkupCarve\Carve\Preservation\TablePreservationOptions|null $run
     *
     * @throws \MarkupCarve\Carve\CarveOptionError Before the tree is read.
     */
    public function __construct(
        TableTarget|string $target,
        array $options,
        private readonly ?TypedOptions $typed = null,
        private readonly ?TablePreservationOptions $run = null,
    ) {
        $resolved = $target instanceof TableTarget ? $target : TableTarget::tryFrom($target);
        if ($resolved === null) {
            throw new CarveOptionError('target', 'unsupported table target');
        }
        $this->target = $resolved;
        $max = $options['maxDiagnostics'] ?? self::DEFAULT_MAX;
        if (!is_int($max) || $max < 0) {
            throw new CarveOptionError('maxDiagnostics', 'not a count');
        }
        $this->max = $max;
        $strict = $options['strictPreservation'] ?? false;
        if (!is_bool($strict)) {
            throw new CarveOptionError('strictPreservation', 'not a boolean');
        }
        $this->strict = $strict;
        unset($options['maxDiagnostics'], $options['strictPreservation']);
        $this->renderOptions = $options;
        $this->settings = $resolved === TableTarget::Html ? $this->renderSettings($options) : $this->exportSettings($resolved, $options);
    }

    /**
     * @throws \MarkupCarve\Carve\Preservation\CarvePreservationError
     */
    public function assess(Document $tree): TablePreservationReport
    {
        // A tree of `parse()` is valid as parsed; any other tree is checked (C2-A-188).
        if (TypedSources::origin($tree) === null) {
            $extensions = isset($this->renderOptions['extensions']) ? ['extensions' => $this->renderOptions['extensions']] : [];
            Engine::validateTree((new ReadonlyInput(jsonObjects: true))->tree($tree), $extensions);
        }
        $dropped = in_array($this->settings->profile, [RenderProfile::Comment, RenderProfile::Minimal], true);
        $findings = new TableFindings($this->max);
        $attributes = new TableAttributes($findings, $this->target, $dropped, $this->settings->sourceLines, $this->settings);
        (new TableAssessment($findings, $attributes, $this->target, $dropped))->walk($tree);
        $report = $findings->report($this->target);
        if ($this->strict && $report->totalDiagnostics > 0) {
            throw new CarvePreservationError($report);
        }

        return $report;
    }

    /**
     * Assesses, then renders the same input with the target renderer; a strict refusal renders nothing. An HTML source
     * is parsed once, for both.
     */
    public function render(Document|string $sourceOrTree): TablePreservationOutput
    {
        if ($this->target === TableTarget::Html) {
            return is_string($sourceOrTree) ? $this->htmlOfSource($sourceOrTree) : $this->html($sourceOrTree);
        }
        $tree = is_string($sourceOrTree) ? Carve::parse($sourceOrTree, $this->parseOptions()) : $sourceOrTree;
        $report = $this->assess($tree);
        $exported = $this->exporter()->export($tree, $this->typed);

        return new TablePreservationOutput($exported->output, $exported->diagnostics, $report);
    }

    private function html(Document $tree): TablePreservationOutput
    {
        $report = $this->assess($tree);
        $rendered = Carve::renderWithDiagnostics($tree, $this->typed, $this->run?->render);

        return new TablePreservationOutput($rendered->html, $rendered->diagnostics, $report);
    }

    /**
     * The readonly render assesses the tree it parses before it renders; a source it does not take keeps the engine
     * path.
     */
    private function htmlOfSource(string $source): TablePreservationOutput
    {
        $replay = null;
        if (!(new RegisteredTransforms())->apply($this->typed)) {
            $report = null;
            $readonly = new ReadonlyHtml();
            $rendered = $readonly->ofSource(
                $source,
                $this->typed,
                true,
                $this->run?->render,
                function (Document $doc) use (&$report): void {
                    $report = $this->assess($doc);
                },
            );
            if ($rendered !== null && $report instanceof TablePreservationReport) {
                return new TablePreservationOutput($rendered->html, $rendered->diagnostics, $report);
            }
            $replay = $readonly->claimReplay();
        }
        ClaimReplay::$pending = $replay;
        try {
            return Engine::renderWithTablePreservation($source, $this);
        } finally {
            ClaimReplay::$pending = null;
        }
    }

    private function exporter(): MarkdownExporter|PlainTextExporter|AnsiExporter
    {
        return match ($this->target) {
            TableTarget::Markdown => new MarkdownExporter(),
            TableTarget::Plain => new PlainTextExporter(),
            default => new AnsiExporter($this->run->useColors ?? true),
        };
    }

    /**
     * The export options that also shape the parse.
     */
    private function parseOptions(): ?TypedOptions
    {
        return $this->typed === null || $this->typed->extensions === [] ? null : new TypedOptions(extensions: $this->typed->extensions);
    }

    /**
     * @param array<string, DecodedValue> $options
     */
    private function renderSettings(array $options): Options
    {
        $settings = Closure::bind(
            static fn (): Options => Options::from(Engine::normalize($options), ['parse', 'resolve', 'render']),
            null,
            Engine::class,
        );

        return $settings();
    }

    /**
     * @param \MarkupCarve\Carve\Preservation\TableTarget $target
     * @param array<string, DecodedValue> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function exportSettings(TableTarget $target, array $options): Options
    {
        if ($target === TableTarget::Ansi && array_key_exists('useColors', $options)) {
            if (!is_bool($options['useColors'])) {
                throw new CarveOptionError('useColors', 'not a boolean');
            }
            unset($options['useColors']);
        }
        (new ExportOptionNames())->check($target->value, array_keys($options));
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

        return Options::from($options);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\Exporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Options;

/**
 * C2-T-074, C2-T-075: the table preservation report, alone or with the render of the same tree.
 *
 * @internal
 */
final class TablePreservation
{
    /**
     * @var int
     */
    private const DEFAULT_MAX = 100;

    private readonly TableTarget $target;

    private readonly int $max;

    private readonly bool $strict;

    /**
     * The options of the target renderer, without the assessment options.
     *
     * @var array<string, mixed>
     */
    private readonly array $renderOptions;

    private readonly Options $settings;

    /**
     * @param \MarkupCarve\Carve\Preservation\TableTarget|string $target
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError Before the tree is read.
     */
    public function __construct(TableTarget|string $target, array $options)
    {
        $resolved = $target instanceof TableTarget ? $target : TableTarget::tryFrom($target);
        if ($resolved === null) {
            throw new OptionError('option target: unsupported table target', path: '/target');
        }
        $this->target = $resolved;
        $max = $options['maxDiagnostics'] ?? self::DEFAULT_MAX;
        if (!is_int($max) || $max < 0) {
            throw new OptionError('option maxDiagnostics: not a count', path: '/maxDiagnostics');
        }
        $this->max = $max;
        $strict = $options['strictPreservation'] ?? false;
        if (!is_bool($strict)) {
            throw new OptionError('option strictPreservation: not a boolean', path: '/strictPreservation');
        }
        $this->strict = $strict;
        unset($options['maxDiagnostics'], $options['strictPreservation']);
        $this->renderOptions = $options;
        $this->settings = $resolved === TableTarget::Html ? self::renderSettings($options) : self::exportSettings($resolved, $options);
    }

    /**
     * @param \MarkupCarve\Carve\Node $tree
     *
     * @throws \MarkupCarve\Carve\Preservation\CarvePreservationError
     */
    public function assess(Node $tree): TablePreservationReport
    {
        $extensions = isset($this->renderOptions['extensions']) ? ['extensions' => $this->renderOptions['extensions']] : [];
        $readerOptions = Closure::bind(static fn (array $o): array => Carve::treeOptions($o), null, Carve::class);
        TreeReader::checkTreeOf($tree, $readerOptions($extensions));
        $dropped = in_array($this->settings->profile, ['comment', 'minimal'], true);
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
     * Assesses, then renders the same tree with the target renderer; a strict refusal renders nothing.
     *
     * @param \MarkupCarve\Carve\Node|string $sourceOrTree
     */
    public function render(Node|string $sourceOrTree): TablePreservationOutput
    {
        $tree = is_string($sourceOrTree) ? Carve::parse($sourceOrTree, $this->parseOptions()) : $sourceOrTree;
        $report = $this->assess($tree);
        $input = is_string($sourceOrTree) && $this->target === TableTarget::Html ? $sourceOrTree : $tree;
        if ($this->target === TableTarget::Html) {
            $rendered = Carve::renderWithDiagnostics($input, $this->renderOptions);

            return new TablePreservationOutput($rendered->html, $rendered->diagnostics, $report);
        }
        $exporter = match ($this->target) {
            TableTarget::Markdown => new MarkdownExporter(),
            TableTarget::Ansi => new AnsiExporter(),
            default => new PlainTextExporter(),
        };
        $exported = $exporter->export($tree, $this->renderOptions);

        return new TablePreservationOutput($exported->output, $exported->diagnostics, $report);
    }

    /**
     * The options of the render that also shape the parse.
     *
     * @return array<string, mixed>
     */
    private function parseOptions(): array
    {
        $names = $this->target === TableTarget::Html ? ['extensions', 'includes', 'headingIds'] : ['extensions'];

        return array_intersect_key($this->renderOptions, array_flip($names));
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function renderSettings(array $options): Options
    {
        $normalize = Closure::bind(static fn (array $o): array => Carve::normalize($o), null, Carve::class);

        return Options::from($normalize($options), ['parse', 'resolve', 'render']);
    }

    /**
     * @param \MarkupCarve\Carve\Preservation\TableTarget $target
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\OptionError
     */
    private static function exportSettings(TableTarget $target, array $options): Options
    {
        if ($target === TableTarget::Ansi && array_key_exists('useColors', $options)) {
            if (!is_bool($options['useColors'])) {
                throw new OptionError('option useColors: not a boolean', path: '/useColors');
            }
            unset($options['useColors']);
        }
        Exporter::checkOptionNames($target->value, $options);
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

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TreeSink;
use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Extension\ReplayedViewTransform;
use MarkupCarve\Carve\Extension\View\CoreFallback;
use MarkupCarve\Carve\Extension\View\ScopedViewTransform;
use MarkupCarve\Carve\Extension\View\ViewTypography;
use MarkupCarve\Carve\Extension\ViewTransform;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\HeadingShift;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\RenderLossRange;
use MarkupCarve\Carve\Include\Expander;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Inline\InlineTally;
use MarkupCarve\Carve\Inline\LinkKeysByFile;
use MarkupCarve\Carve\Json\EngineIncludeScope;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Json\ViewCheck;
use MarkupCarve\Carve\Layout\LayoutBuilder;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\Preservation\TablePreservation;
use MarkupCarve\Carve\Preservation\TablePreservationOutput;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Walk;
use MarkupCarve\Carve\Resolve\WalkView;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use MarkupCarve\Carve\Writer\ReadbackScope;
use MarkupCarve\Carve\Writer\Writer;
use Throwable;
use UnexpectedValueException;
use function is_array;
use function is_string;
use function strlen;

/**
 * Operations extracted from the facade without changing their call contract.
 *
 * @internal
 */
trait ParseOperations
{
/**
 * Parse and resolve: the tree of a source.
 *
 * @param string $source
 * @param \MarkupCarve\Carve\Options|array<string, mixed> $options
 * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
 *
 * @return \MarkupCarve\Carve\Node
 */
    public static function parse(string $source, TypedOptions|array $options = [], bool $positions = true): Node
    {
        $opts = $options instanceof TypedOptions
            ? (new OptionsConverter($options))->toInternalFor(['parse', 'resolve'])
            : EngineOptions::from(self::normalize($options), ['parse', 'resolve']);
        $doc = self::parsed($source, $opts)[0];

        return $positions ? self::remember($doc, $source) : $doc;
    }

    /**
     * `parse()` of one group of blocks the writer reads back in the scope of its whole document (carve-js
     * `buildSource` with `linkKeys` and `abbreviations`).
     *
     * @internal
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\ReadbackScope $scope
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function parseInScope(string $source, array $options, ReadbackScope $scope): Node
    {
        $opts = EngineOptions::from(self::normalize($options), ['parse', 'resolve']);

        return self::remember(self::parsed($source, $opts, readScope: $scope)[0], $source);
    }

    /**
     * Parse and resolve, with the entries of the parse channel (C2-A-173).
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     *
     * @return \MarkupCarve\Carve\ParsedTree
     */
    public static function parseWithDiagnostics(
        string $source,
        TypedOptions|array $options = [],
        bool $positions = true,
    ): ParsedTree {
        $opts = $options instanceof TypedOptions
            ? (new OptionsConverter($options))->toInternalFor(['parse', 'resolve'])
            : EngineOptions::from(self::normalize($options), ['parse', 'resolve']);
        [$doc, $findings] = self::parsed($source, $opts);
        [$entries, $suppressed] = Cap::apply($findings->finish($doc), $opts, false);

        return new ParsedTree($positions ? self::remember($doc, $source) : $doc, $entries, $suppressed);
    }

    /**
     * Parse and resolve, with the source-layout record of the input (C2-L-001, C2-L-003: the tree is the same).
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Options|array<string, mixed> $options
     * @param bool $positions Whether the returned tree carries source positions (C2-A-138).
     *
     * @return \MarkupCarve\Carve\ParsedLayout
     */
    public static function parseWithLayout(string $source, TypedOptions|array $options = [], bool $positions = true): ParsedLayout
    {
        $opts = $options instanceof TypedOptions
            ? (new OptionsConverter($options))->toInternalFor(['parse', 'resolve'])
            : EngineOptions::from(self::normalize($options), ['parse', 'resolve']);
        [$doc, $findings] = self::parsed($source, $opts);
        [$entries, $suppressed] = Cap::apply($findings->finish($doc), $opts, false);

        return new ParsedLayout(
            $positions ? self::remember($doc, $source) : $doc,
            LayoutBuilder::build($source, $doc),
            $entries,
            $suppressed,
        );
    }

    public static function supportsIncrementalParagraphReuse(): bool
    {
        return true;
    }

    /**
     * Render, with the entries of the parse and the render-loss channels (C2-A-173). A tree has no parse entries.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input Carve source, or a tree (see `render()`).
     * @param \MarkupCarve\Carve\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host PHP-only render switches.
     * @param bool $parseEntries Whether the caller reads the parse channel.
     * @param \MarkupCarve\Carve\EngineReplay|null $replay
     *
     * @return \MarkupCarve\Carve\RenderResult
     */
    public static function renderWithDiagnostics(
        Node|array|string $input,
        TypedOptions|array $options = [],
        ?PhpRender $host = null,
        bool $parseEntries = true,
        ?EngineReplay $replay = null,
    ): RenderResult {
        return self::renderDetailed($input, [], $options, $host, parseEntries: $parseEntries, replay: $replay);
    }

    /**
     * C2-T-054: the resolved render tree before document transforms or HTML.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input
     * @param \MarkupCarve\Carve\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host PHP-only render switches.
     */
    public static function renderView(Node|array|string $input, TypedOptions|array $options = [], ?PhpRender $host = null): Node
    {
        $opts = $options instanceof TypedOptions
            ? (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])
            : EngineOptions::from(self::normalize($options), ['parse', 'resolve', 'render']);
        $host?->apply($opts);

        return self::renderViewWith($input, $opts);
    }

    /**
     * Builds the transient render view inside the render typography context.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input
     * @param \MarkupCarve\Carve\EngineOptions $opts
     */
    private static function renderViewWith(Node|array|string $input, EngineOptions $opts): Node
    {
        if (is_string($input)) {
            self::checkRenderInput($input, $opts);
            [$doc] = self::parsed($input, $opts, true, true);
        } else {
            [$doc] = self::resolvedTree($input, $opts, true, false, true);
        }
        HeadingShift::apply($doc, $opts->headingShift, $opts->rendered);
        $source = is_string($input) ? $input : ($input instanceof Node ? self::sourceOf($input) : null);
        TreeEncoder::materializeRenderOrigins($doc, $source);

        return $doc;
    }

    /**
     * C2-X-053 to C2-X-055: run named host passes on a copied resolved view before HTML rendering.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param \MarkupCarve\Carve\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host PHP-only render switches.
     * @param bool $withRegistered
     * @param \MarkupCarve\Carve\EngineReplay|null $replay
     */
    public static function renderWithDocumentTransforms(
        Node|array|string $input,
        array $transforms,
        TypedOptions|array $options = [],
        ?PhpRender $host = null,
        bool $withRegistered = true,
        ?EngineReplay $replay = null,
    ): RenderResult {
        return self::renderDetailed($input, $transforms, $options, $host, $withRegistered, replay: $replay);
    }

    /**
     * C2-T-075 for an HTML source the readonly render does not take: assesses the parsed tree, then renders it; the
     * source is parsed once, for both.
     *
     * @throws \LogicException
     */
    public static function renderWithTablePreservation(
        string $source,
        TablePreservation $run,
        ?EngineReplay $replay = null,
    ): TablePreservationOutput {
        $report = null;
        $rendered = self::renderDetailed(
            $source,
            [],
            $run->renderOptions,
            assess: static function (Node $doc) use ($run, $source, &$report): void {
                $report = $run->assess(TypedSources::typed($doc, $source));
            },
            replay: $replay,
        );
        $report ??= throw new LogicException('source not assessed');

        return new TablePreservationOutput($rendered->html, $rendered->diagnostics, $report);
    }

    /**
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param \MarkupCarve\Carve\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host PHP-only render switches.
     * @param bool $withRegistered False when `$transforms` already holds the transforms of the registered extensions.
     * @param \Closure|null $assess
     * @param bool $parseEntries Whether the caller reads the parse channel.
     * @param \MarkupCarve\Carve\EngineReplay|null $replay
     */
    private static function renderDetailed(
        Node|array|string $input,
        array $transforms,
        TypedOptions|array $options,
        ?PhpRender $host = null,
        bool $withRegistered = true,
        ?Closure $assess = null,
        bool $parseEntries = true,
        ?EngineReplay $replay = null,
    ): RenderResult {
        $opts = $options instanceof TypedOptions
            ? (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])
            : EngineOptions::from(self::normalize($options), ['parse', 'resolve', 'render']);
        $host?->apply($opts);
        $opts->replay = $replay;
        if ($withRegistered) {
            $transforms = [...self::registeredTransforms($opts->extensions), ...$transforms];
        }

        return self::renderDetailedWith($input, $transforms, $opts, $assess, $parseEntries);
    }

    /**
     * The resolved tree of a render source with the source, its resolver facts and parse findings.
     *
     * @param string $input
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param (\Closure(\MarkupCarve\Carve\Node): void)|null $assess Reads the parsed tree of a source before it renders.
     *
     * @return array{\MarkupCarve\Carve\Node, string, \MarkupCarve\Carve\Resolve\Facts|null, \MarkupCarve\Carve\Diagnostics\Findings}
     */
    private static function renderInput(string $input, EngineOptions $opts, ?Closure $assess): array
    {
        self::checkRenderInput($input, $opts);
        [$doc, $findings, $facts] = self::parsed($input, $opts, true);
        if ($assess !== null) {
            $assess($doc);
        }
        // carve#7241: the TOC placement budget measures authored title nodes with their positions.
        $doc->layout['transformSource'] = $input;

        return [$doc, $input, $facts, $findings];
    }

    /**
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param (\Closure(\MarkupCarve\Carve\Node): void)|null $assess Reads the parsed tree of a source before it renders.
     * @param bool $parseEntries Whether the caller reads the parse channel.
     */
    private static function renderDetailedWith(
        Node|array|string $input,
        array $transforms,
        EngineOptions $opts,
        ?Closure $assess = null,
        bool $parseEntries = true,
    ): RenderResult {
        return self::viewResult(self::transformedView($input, $transforms, $opts, $assess), $opts, $parseEntries);
    }

    /**
     * C2-X-053: the resolved view of a render after the heading shift and `$transforms`.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param (\Closure(\MarkupCarve\Carve\Node): void)|null $assess Reads the parsed tree of a source before it renders.
     */
    private static function transformedView(
        Node|array|string $input,
        array $transforms,
        EngineOptions $opts,
        ?Closure $assess = null,
    ): TransformedView {
        [$doc, $source, $facts, $findings] = is_string($input)
            ? self::renderInput($input, $opts, $assess)
            : [...self::resolvedTree($input, $opts), new Findings()];
        $shiftAbove = HeadingShift::apply($doc, $opts->headingShift, $opts->rendered);
        $shiftPath = $shiftAbove !== null ? (Findings::paths($doc)[$shiftAbove] ?? null) : null;
        $transformEntries = [];
        $findingsRoot = $doc;
        if ($transforms !== []) {
            SnippetExpander::markDefinitions($doc);
            [$view, $transformEntries] = self::transformWithoutCollector($doc, $opts, $transforms);
            // The parse findings name nodes of the resolved document, which a transformed view does not hold.
            $findingsRoot = $view ?? Node::of(NodeType::Document);
            if ($view !== null) {
                SnippetExpander::carry($doc, $view);
                $doc = $view;
                SnippetExpander::refuseTransformed($doc);
                $facts = Resolver::resolve($doc, $source, $opts, true)->facts;
            }
        }

        return new TransformedView($doc, $source, $facts, $findings, $findingsRoot, $transformEntries, $shiftAbove, $shiftPath);
    }

    private static function viewResult(TransformedView $view, EngineOptions $opts, bool $parseEntries): RenderResult
    {
        [$doc, $source] = [$view->doc, $view->source];
        [$html, $log] = HtmlRenderer::renderWithLog($doc, $opts, $source, $view->facts, true, $view->shiftAbove, true);
        $entries = $parseEntries ? $view->findings->finish($view->findingsRoot) : [];
        array_push($entries, ...$view->failures);
        foreach ((new RenderLossRange())->findings($log, $source, $doc)->finish($doc) as $i => $loss) {
            $entry = $log->entries[$i];
            $severity = $opts->strictLosses ? Severity::Error : Severity::from($entry['severity']);
            $path = $entry['code'] === HeadingShift::CODE ? $view->shiftPath : $loss->path;
            if ($path !== null && $entry['field'] !== null) {
                $path .= '/' . str_replace(['~', '/'], ['~0', '~1'], $entry['field']);
            }
            $entries[] = new Diagnostic(
                new RecordCode(
                    $entry['code'],
                ),
                $severity,
                Channel::from($entry['channel']),
                $entry['message'],
                $path,
                $loss->range,
                $loss->file,
            );
        }

        [$entries, $suppressed] = Cap::apply($entries, $opts, true);

        return new RenderResult($opts->strictLosses && $log->entries !== [] ? '' : $html, $entries, $suppressed);
    }

    /**
     * The HTML of a render that runs the registered document transforms; under `strictLosses` a loss, a failed
     * transform included, throws.
     *
     * @param \MarkupCarve\Carve\Node|array<string, mixed>|string $input
     * @param \MarkupCarve\Carve\Options|array<string, mixed> $options
     * @param \MarkupCarve\Carve\EngineOptions $opts
     *
     * @return string
     */
    private static function transformedHtml(Node|array|string $input, TypedOptions|array $options, EngineOptions $opts): string
    {
        $host = new PhpRender($opts->xhtml, $opts->stripAuthoredStyle);

        return self::withoutLosses(self::renderDetailed($input, [], $options, $host, replay: $opts->replay), $opts);
    }

    /**
     * @throws \MarkupCarve\Carve\CarveRenderError Under `strictLosses`, a loss or a failed transform.
     */
    private static function withoutLosses(RenderResult $result, EngineOptions $opts): string
    {
        $lost = array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss,
        ));
        if ($lost !== [] && $opts->strictLosses) {
            throw new CarveRenderError($lost);
        }

        return $result->html;
    }

    /**
     * C2-H-219: the view of a tree that `renderDiff` compares, after the registered document transforms. Under
     * `strictLosses` a failed transform of either tree refuses the diff.
     *
     * @param \MarkupCarve\Carve\Node $input
     * @param array<string, mixed> $options
     */
    public static function diffView(Node $input, array $options): TransformedView
    {
        $opts = EngineOptions::from(self::normalize($options), ['parse', 'resolve', 'render']);

        $view = self::transformedView($input, self::registeredTransforms($opts->extensions), $opts);
        self::withoutLosses(new RenderResult('', $view->failures), $opts);

        return $view;
    }

    /**
     * The HTML `render()` writes for the tree of a `diffView()`; no transform runs again.
     *
     * @param \MarkupCarve\Carve\TransformedView $view
     * @param array<string, mixed> $options
     */
    public static function diffViewHtml(TransformedView $view, array $options): string
    {
        $opts = EngineOptions::from(self::normalize($options), ['parse', 'resolve', 'render']);

        return self::withoutLosses(self::viewResult($view, $opts, false), $opts);
    }

    /**
     * C2-X-053: the document transforms of the registered extensions, in registration order.
     *
     * @param array<mixed> $extensions
     *
     * @return array<\MarkupCarve\Carve\Extension\DocumentTransform>
     */
    private static function registeredTransforms(array $extensions): array
    {
        $transforms = [];
        foreach ($extensions as $extension) {
            if ($extension instanceof ExtensionDefinition && $extension->documentTransform !== null) {
                $transforms[] = new DocumentTransform($extension->name, $extension->documentTransform);
            }
        }

        return $transforms;
    }

    /**
     * `applyDocumentTransforms()` with the cycle collector off: the view copies are acyclic, and a collector run
     * on the copies of a large document costs more than the transforms.
     *
     * @param \MarkupCarve\Carve\Node $doc
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param array<mixed> $transforms
     *
     * @return array{\MarkupCarve\Carve\Node|null, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>}
     */
    private static function transformWithoutCollector(Node $doc, EngineOptions $opts, array $transforms): array
    {
        $gc = self::collectorOff();
        try {
            return self::applyDocumentTransforms($doc, $opts, $transforms);
        } finally {
            if ($gc) {
                gc_enable();
            }
        }
    }

    /**
     * C2-X-055: a view a transform gives back unchanged is not checked again, since every node it kept passed the same
     * checks before the transform ran.
     *
     * @param \MarkupCarve\Carve\Node $doc
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param array<mixed> $transforms
     *
     * @return array{\MarkupCarve\Carve\Node|null, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>} The final view,
     *   or null when no transform changed the resolved document, and the failures.
     */
    private static function applyDocumentTransforms(Node $doc, EngineOptions $opts, array $transforms): array
    {
        $view = $doc;
        $changedView = false;
        $entries = [];
        $beforeIds = null;
        foreach ($transforms as $transform) {
            if (!$transform instanceof DocumentTransform) {
                throw new CarveOptionError('documentTransforms', 'invalid registration');
            }
            $candidate = Extensions::copy($view);
            try {
                $run = (new CoreFallback())->inRender($transform->transform, $opts);
                $changed = self::engineRun($run, new ViewTypography($opts->smartTypography, $opts->quotes))($candidate);
                // An engine-view transform may rewrite a node's `type`; read it, not the kind set before the run.
                if ($changed->type !== NodeType::Document->value) {
                    throw new UnexpectedValueException('document transform did not return a document');
                }
                if (Extensions::same($changed, $view)) {
                    $view = $changed;

                    continue;
                }
                $changed->syncKinds();
                $beforeIds ??= self::authoredIdCounts($view, $opts);
                $afterIds = self::authoredIdCounts($changed, $opts);
                foreach ($afterIds as $id => $count) {
                    if ($count > 1 && $count > ($beforeIds[$id] ?? 0)) {
                        throw new UnexpectedValueException('document transform duplicated an authored id');
                    }
                }
                $reader = self::readerExtensions($opts->extensions);
                if (!ViewCheck::passes($changed, $reader)) {
                    TreeReader::checkTreeOf($changed, $reader, $view);
                }
                $view = $changed;
                $changedView = true;
                $beforeIds = $afterIds;
            } catch (Throwable) {
                $entries[] = new Diagnostic(
                    new RecordCode(
                        'extension-transform-failed',
                    ),
                    Severity::Warning,
                    Channel::RenderLoss,
                    'Document transform failed: ' . $transform->name . '.',
                    '',
                );
            }
        }

        return [$changedView ? $view : null, $entries];
    }

    /**
     * The engine call of a view transform: a built-in edits the engine view itself, a host transform gets the view as
     * readonly nodes, and its changed view is read back into engine nodes.
     *
     * @return \Closure(\MarkupCarve\Carve\Node): \MarkupCarve\Carve\Node
     */
    private static function engineRun(ViewTransform $transform, ViewTypography $typography): Closure
    {
        if ($transform instanceof EngineViewTransform) {
            return $transform->engine;
        }

        return static function (Node $view) use ($transform, $typography): Node {
            $main = $view->layout['transformSource'] ?? null;
            $map = new TypedNodeMap(is_string($main) ? ['' => $main] + $view->includeSources : []);
            // A replay pairs the view the readonly path handed the host with this one, which has the same shape.
            if ($transform instanceof ReplayedViewTransform) {
                $map->adopt($transform->input, $view);
                $typed = $transform->input;
            } else {
                $typed = $map->typed($view);
            }
            if (!$typed instanceof Document) {
                throw new UnexpectedValueException('document transform did not get a document');
            }
            $result = $transform instanceof ScopedViewTransform
                ? $transform->transformIn($typed, new EngineIncludeScope($map), $typography)
                : $transform->transform($typed);
            $engine = $map->engineOf($result);
            if ($engine !== $view) {
                // The root facts a host cannot build: the included sources and the source of the view.
                $engine->includeSources = $view->includeSources;
                $engine->layout += $view->layout;
            }

            return $engine;
        };
    }

    /**
     * @return array<string, int>
     */
    private static function authoredIdCounts(Node $doc, EngineOptions $opts): array
    {
        $walkView = new WalkView($opts->rendered);
        $counts = [];
        $pending = [$doc];
        while ($pending !== []) {
            $node = array_pop($pending);
            $attrs = $node->attrs();
            if ($attrs instanceof Attrs && $attrs->id !== null) {
                $counts[$attrs->id] = ($counts[$attrs->id] ?? 0) + 1;
            }
            // A count needs no document order.
            array_push($pending, ...Walk::kids($node, $walkView));
        }

        return $counts;
    }

    private static function checkRenderInput(string $source, EngineOptions $opts): void
    {
        $max = $opts->profile === RenderProfile::Full ? null : Profile::maxLength($opts->profile);
        if ($max !== null && strlen($source) > $max) {
            throw new CarveInputError($opts->profile, $max);
        }
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param bool $keep Keep the facts of the resolve for the renderer.
     * @param bool $origins
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $readScope The scope of an outer document (`parseInScope()`).
     *
     * @return array{0: \MarkupCarve\Carve\Node, 1: \MarkupCarve\Carve\Diagnostics\Findings, 2: \MarkupCarve\Carve\Resolve\Facts|null}
     */
    private static function parsed(
        string $source,
        EngineOptions $opts,
        bool $keep = false,
        bool $origins = false,
        ?ReadbackScope $readScope = null,
    ): array {
        $gc = self::collectorOff();
        $tally = new InlineTally();
        try {
            [$doc, $findings, $hasInclude] = self::stages($source, scope: $readScope, tally: $tally);
            self::expand($doc, $findings, $opts, $hasInclude, $tally);
            if ($opts->extensions !== []) {
                $linkKeys = (new LinkKeysByFile())->of($doc);
                Extensions::apply(
                    $doc,
                    $opts->extensions,
                    static fn (Node $div): string => self::divBody($div, $linkKeys[$div->file ?? ''] ?? []),
                    $findings,
                    $source,
                    $opts->replay?->takeClaims(),
                    $opts->textQuotes(),
                );
            }
            if ($keep) {
                SnippetExpander::expand($doc, $opts->roundtrip, $opts->semanticKeys, $opts->extensions === [], $origins);
            }
            $facts = Resolver::resolve($doc, $source, $opts, $keep, $findings, $keep)->facts;
            // Only an abbreviation of the parse or a node of an extension can carry an expansion.
            if (!$keep && ($opts->extensions !== [] || $tally->abbreviation)) {
                TreeEncoder::limitParsedExpansions($doc, strlen($source));
            }

            return [$doc, $findings, $facts];
        } finally {
            if ($gc) {
                gc_enable();
            }
        }
    }

    /**
     * C2-X-026: the canonical spelling of the blocks of a div, for the source record of an extension.
     *
     * @param \MarkupCarve\Carve\Node $div
     * @param array<string, true> $linkKeys
     *
     * @return string
     */
    private static function divBody(Node $div, array $linkKeys): string
    {
        $blocks = (new TreeEncoder())->encode($div, null)['children'] ?? [];

        return Writer::writeBlocks(is_array($blocks) ? $blocks : [], ['linkKeys' => $linkKeys]);
    }

    /**
     * The tree is acyclic and freed whole; the cycle collector would rescan it on every allocation
     * burst, which made large documents superlinear. The caller restores the state.
     *
     * @return bool Whether the collector was on.
     */
    private static function collectorOff(): bool
    {
        $gc = gc_enabled();
        gc_disable();

        return $gc;
    }

    /**
     * Parse without resolving.
     *
     * @param string $source
     * @param array<string, string> $inheritedAbbreviations
     * @param bool $fileStart
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope The scope of an outer document (`parseInScope()`).
     * @param array<string, true> $inheritedLinkKeys Keys from the files that include this source.
     * @param \MarkupCarve\Carve\Inline\InlineTally|null $tally Records what the inline pass read, for the caller.
     * @param int $linesAbove The lines of the file above the source, for a selection of an included file.
     *
     * @return array{0: \MarkupCarve\Carve\Node, 1: \MarkupCarve\Carve\Diagnostics\Findings, 2: bool}
     */
    private static function stages(
        string $source,
        array $inheritedAbbreviations = [],
        bool $fileStart = true,
        ?ReadbackScope $scope = null,
        array $inheritedLinkKeys = [],
        ?InlineTally $tally = null,
        int $linesAbove = 0,
    ): array {
        $sink = new TreeSink($source, $linesAbove);
        $parser = new BlockParser($sink);
        $parser->parse($source, $fileStart);
        $doc = $sink->root;
        assert($doc !== null);
        if ($parser->plusEvents !== []) {
            $doc->layout['plus'] = $parser->plusEvents;
        }
        unset($parser);
        $ctx = $sink->hasDefinition ? InlineContext::collect($doc, $source) : new InlineContext();
        if ($scope !== null) {
            if ($scope->folded) {
                $ctx->scopeFolded($scope->linkKeys, $scope->abbreviations);
            } else {
                $ctx->scope($scope->linkKeys, $scope->abbreviations);
            }
        }
        $ctx->linkKeys += $inheritedLinkKeys;
        foreach ($inheritedAbbreviations as $key => $expansion) {
            $ctx->abbreviations[$key] ??= $expansion;
        }
        InlineRunner::run($doc, $source, $ctx);
        if ($tally !== null) {
            $tally->abbreviation = $tally->abbreviation || $ctx->abbreviation;
        }
        // What the parse made, so a document with no snippet skips the snippet walks (C2-N-090, C2-N-091).
        $doc->layout['parsedSnippetUse'] = $sink->hasSnippetUse || $ctx->snippetUse;
        $doc->layout['parsedSnippetDefinition'] = $sink->hasSnippetDefinition;
        if (str_contains($source, "\0") || !mb_check_encoding($source, 'UTF-8')) {
            NulReplacer::apply($doc);
        }

        return [$doc, $sink->findings, $sink->hasInclude];
    }

    private static function expand(Node $doc, Findings $findings, EngineOptions $opts, bool $hasInclude, InlineTally $tally): void
    {
        if ($opts->includeResolver !== null) {
            $doc->f['stages'] = ['includeExpansion'];
        }
        if (!$hasInclude) {
            return;
        }
        (new Expander($opts, $findings, self::stages(...), $tally, $opts->replay?->includes))->expand($doc);
    }
}

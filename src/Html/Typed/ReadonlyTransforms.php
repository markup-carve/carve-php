<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Extension\ClaimLog;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ReplayedViewTransform;
use MarkupCarve\Carve\Extension\View\CoreFallback;
use MarkupCarve\Carve\Extension\View\ScopedViewTransform;
use MarkupCarve\Carve\Extension\View\ViewTypography;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\HeadingShift;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\RenderFacts;
use MarkupCarve\Carve\Include\IncludeReplay;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\ParseResult;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\RenderView;
use MarkupCarve\Carve\StrictLosses;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use Throwable;
use UnexpectedValueException;

/**
 * C2-X-053 to C2-X-055 on readonly nodes: the typed parse (or an unchanged `parse()` result) is the render view, each
 * transform gets the view and returns it, and the final view renders through the readonly renderer.
 *
 * A changed view is resolved again on readonly nodes (TypedViewResolver), as the engine resolves the transformed view.
 * Null sends the call to the engine path. Everything that decides it is checked before a transform runs, except a
 * render loss and a changed view the resolver refuses; the engine path then replays what each transform gave.
 *
 * @internal
 */
final class ReadonlyTransforms
{
    use TypedChildren;

    private Options $opts;

    /**
     * Every transform in the order the render runs them, the ones that ran here replaced by their replay.
     *
     * @var array<\MarkupCarve\Carve\Extension\DocumentTransform>
     */
    private array $replayed = [];

    private bool $ran = false;

    private ?ClaimReplay $claimReplay = null;

    private ?IncludeReplay $includeReplay = null;

    /**
     * The snippet nodes of a changed view (C2-N-095), read against the view the transforms were handed.
     */
    private ?TypedUnexpandedSnippets $unexpanded = null;

    private ?TypedViewCopies $copies = null;

    /**
     * The view the transforms get holds snippet copies.
     */
    private bool $usesExpanded = false;

    /**
     * The final view holds a snippet node or metadata (C2-N-095), as the last authoredIds() walk of it found.
     */
    private bool $snippetNodes = false;

    /**
     * The source of the render, for the positions of the nodes an engine-node transform builds with offsets.
     */
    private ?string $source = null;

    /**
     * @var array<string, string> The text of each included file, by id.
     */
    private array $includeSources = [];

    private bool $walkedSnippetNodes = false;

    /**
     * The roundtrip carriers of the copies in the view the transforms were handed (C2-H-215).
     */
    private ?TypedCopyCarriers $carriers = null;

    /**
     * @param int $leastLosses The least number of losses the record keeps, over `maxLosses`: 1 for `StrictLosses::html()`.
     * @param \MarkupCarve\Carve\Html\RenderFacts $facts
     */
    public function __construct(private readonly int $leastLosses = 0, private readonly RenderFacts $facts = new RenderFacts())
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document|string $input
     * @param array<object> $transforms
     * @param \MarkupCarve\Carve\Options|null $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host
     *
     * @return \MarkupCarve\Carve\RenderResult|null
     */
    public function of(Document|string $input, array $transforms, ?TypedOptions $options, ?PhpRender $host): ?RenderResult
    {
        $this->opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);
        $this->opts->maxLosses = max($this->leastLosses, $this->opts->maxLosses);
        $host?->apply($this->opts);
        // C2-X-032: an extension node a renderer claims is walked through its view, as the renderer walks it.
        $this->extensionView = $this->opts->rendered === [] ? null : new TypedExtensionView($this->opts->rendered);
        $all = $this->transforms($transforms);
        if ($all === null || !(new TypedHtmlRenderer($this->opts, true))->supports()) {
            return null;
        }

        return is_string($input) ? $this->ofSource($input, $all) : $this->ofTree($input, $all, $options, $host);
    }

    /**
     * The transforms get the render view of the source's typed parse. An unchanged view renders as
     * `renderWithDiagnostics()` renders the source; the parse entries name no node of the view (C2-X-055).
     *
     * @param string $source
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $all
     *
     * @throws \MarkupCarve\Carve\CarveInputError
     */
    private function ofSource(string $source, array $all): ?RenderResult
    {
        $this->source = $source;
        $max = Profile::maxLength($this->opts->profile);
        if ($max !== null && strlen($source) > $max) {
            throw new CarveInputError($this->opts->profile, $max);
        }
        $includes = null;
        if ($this->opts->includeResolver !== null) {
            $includes = new IncludeReplay($this->opts->includeResolver);
            $this->opts->includeResolver = $includes->resolve(...);
        }
        $claims = new ClaimLog();
        $result = $this->parsedAndRendered($source, $all, $claims);
        // The engine path parses again: the claims and includes this parse made are replayed, not asked twice.
        $this->claimReplay = $result === null ? $this->claimReplay ?? $claims->replay : null;
        $this->includeReplay = $result === null ? $includes : null;

        return $result;
    }

    /**
     * @param string $source
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $all
     * @param \MarkupCarve\Carve\Extension\ClaimLog $claims
     */
    private function parsedAndRendered(string $source, array $all, ClaimLog $claims): ?RenderResult
    {
        $html = new ReadonlyHtml($this->facts);
        $parse = $html->sourceParse($this->opts, $source, $claims);
        if ($parse === null) {
            return null;
        }
        $ownLines = $html->ownLines($this->opts, true);
        $parsed = $parse->parse($source, true, $ownLines);

        return $this->fromParsed($html, $parsed, $source, $all, $ownLines);
    }

    /**
     * @param \MarkupCarve\Carve\Html\Typed\ReadonlyHtml $html
     * @param \MarkupCarve\Carve\ParseResult $parsed
     * @param string $source
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $all
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines
     */
    private function fromParsed(ReadonlyHtml $html, ParseResult $parsed, string $source, array $all, ?OwnLines $ownLines): ?RenderResult
    {
        $this->includeSources = TypedSources::origin($parsed->tree)->includeSources ?? [];
        $views = new ReadonlyRenderView();
        $view = $views->ofResolvedParse($parsed->tree, $this->opts, $source);
        $this->usesExpanded = $this->holdsUses($parsed->tree);
        $run = $view === null ? null : $this->applied($view, $all, $views->expansion);
        if ($run === null) {
            return null;
        }
        [$final, $failures] = $run;
        // Without a transform the engine finishes the findings against the parse itself (C2-X-055).
        $entries = [...$all === [] ? $parsed->diagnostics : $this->parseEntries($parsed->diagnostics), ...$failures];
        $suppressed = $parsed->suppressedDiagnostics;
        if ($final === null) {
            return $html->ofParsed($parsed, $source, $this->opts, $ownLines, $entries, $suppressed, true);
        }

        $expansion = $this->usesExpanded ? $this->expansionLosses($views->expansion, $view, $view, $parsed->tree) : [];

        $ownLines = $this->ownLinesOf($ownLines, $view, $parsed->tree);

        return $expansion === null ? null : $this->changed($final, $view, $entries, $suppressed, $source, $ownLines, $expansion);
    }

    /**
     * The transforms get the render view of a tree. An unchanged view renders as `renderWithDiagnostics()` renders
     * the tree.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $all
     * @param \MarkupCarve\Carve\Options|null $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host
     */
    private function ofTree(Document $doc, array $all, ?TypedOptions $options, ?PhpRender $host): ?RenderResult
    {
        $this->source = TypedSources::origin($doc)?->source;
        $this->includeSources = TypedSources::origin($doc)->includeSources ?? [];
        $view = $this->unchanged($doc);
        // A tree the render resolves again gets the render view, whose copies name no origin in the view a transform
        // gets.
        $uses = $this->holdsUses($doc);
        $this->usesExpanded = $uses;
        $views = new ReadonlyRenderView();
        if ($view === null) {
            $json = $views->of($doc, $options, $host, !$uses);
            $view = $this->decodedView($json, $uses ? $views->encoded : null);
            if ($view !== null && $views->encoded !== null) {
                $views->expansion?->carriers?->along($views->encoded, $view);
            }
        }
        $run = $view === null ? null : $this->applied($view, $all, $views->expansion);
        if ($run === null) {
            return null;
        }
        [$final, $entries] = $run;
        if ($final === null) {
            return (new ReadonlyHtml($this->facts))->transformedTree($doc, $this->opts, $entries, 0);
        }

        $origin = TypedSources::origin($doc);
        $expansion = $uses ? $this->expansionLosses($views->expansion, $views->encoded, $view, $doc) : [];
        if ($expansion === null) {
            return null;
        }

        $ownLines = $this->ownLinesOf($origin?->ownLines, $view, $doc);

        return $this->changed($final, $view, $entries, 0, $origin?->source, $ownLines, $expansion);
    }

    /**
     * The transform view of a tree with snippet uses is encoded without transient origins.
     */
    private function decodedView(?string $json, ?Document $expanded): ?Document
    {
        if ($json === null) {
            return null;
        }

        return $expanded === null ? (new RenderView($json))->tree() : TreeReader::document($json, expanded: new TreeDepth($expanded));
    }

    /**
     * The transforms run on the view: the final view, or null when none changed it, and the failures. Null when a
     * changed view holds a kind only the engine path resolves again.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $all
     * @param \MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets|null $expansion The expansion of the view's copies.
     *
     * @return array{\MarkupCarve\Carve\Ast\Node\Document|null, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>}|null
     */
    private function applied(Document $view, array $all, ?TypedMarkdownSnippets $expansion): ?array
    {
        // C2-N-053: a scoped transform looks a key up in the file of its use (EXT-153). A snippet copy reads the scopes
        // around its definition's file, which only the engine path keeps when an include defines keys of its own.
        if ($this->usesExpanded && $this->scoped($all) && $this->holdsOwnScope($view)) {
            return null;
        }
        $this->replayed = $all;
        try {
            return $this->apply($view, $all, $this->usesExpanded ? $expansion?->carriers : null);
        } catch (UnsupportedNode) {
            return null;
        }
    }

    /**
     * A changed view resolved again on readonly nodes (TypedViewResolver), as the engine resolves the transformed view.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $final
     * @param \MarkupCarve\Carve\Ast\Node\Document $view The view the transforms were handed, which a heading
     *   shift already raised (C2-H-208).
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param int $suppressed
     * @param string|null $source
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines
     * @param array<\MarkupCarve\Carve\Html\RenderLoss> $expansion The losses of the uses the view's expansion refused.
     */
    private function changed(
        Document $final,
        Document $view,
        array $entries,
        int $suppressed,
        ?string $source,
        ?OwnLines $ownLines,
        array $expansion = [],
    ): ?RenderResult {
        // C2-N-092: a copy resolves in the file of its definition, which only the engine keeps through a transform.
        if ($this->copies !== null && ($this->unexpanded?->included() === true || $this->holdsOwnScope($view))) {
            return null;
        }
        $final = $this->snippetNodes ? $this->unexpanded?->rewrite($final) ?? $final : $final;
        // A snippet node a transform put into a copy is reported as the engine locates a loss in a copy, which an
        // edited copy no longer shows.
        if ($this->copies !== null && ($this->unexpanded->losses ?? []) !== []) {
            return null;
        }
        try {
            $resolution = (new TypedViewResolver($this->opts))->resolve($final);
        } catch (UnsupportedNode) {
            return null;
        }
        $shifted = $this->opts->headingShift === 0 ? null : $view;
        $renderer = new TypedHtmlRenderer($this->opts, true, $shifted);
        $out = $renderer->renderLogged($final, true, true, $ownLines, false, $resolution, copyCarriers: $this->carriers);
        $renderer->release();
        if ($out === null) {
            return null;
        }
        // The expansion's losses come before the render's own (C2-N-093), then those of the snippet nodes a transform
        // inserted (C2-N-095).
        $first = [...$expansion, ...$this->unexpanded->losses ?? []];
        $out = $first === []
            ? $out : new TypedRendered($out->html, array_values([...$first, ...$out->losses]), $out->authored, $out->escapedRaw);

        return $this->result($final, $out, $entries, $suppressed, $source, $view);
    }

    /**
     * C2-X-055: the findings finish against the transformed view, which holds no node of the parse, so a parse entry
     * keeps its range and loses its node path and include chain. A render loss keeps the chain (C2-T-020).
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function parseEntries(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $d): Diagnostic => $d->path === null || $d->path === '' ? $d : new Diagnostic(
            new RecordCode(
                $d->code->value,
            ),
            $d->severity,
            $d->channel,
            $d->message,
            null,
            $d->range,
            $d->file,
            $d->foreignType,
            $d->channel === Channel::RenderLoss ? $d->includedBy : null,
            $d->sourceLine,
            $d->fidelity,
            $d->confidence,
        ), $diagnostics);
    }

    /**
     * The entries, then the render losses, capped once (C2-H-205); under `strictLosses` a counted loss empties the HTML.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\Html\Typed\TypedRendered $out
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param int $suppressed
     * @param string|null $source
     * @param \MarkupCarve\Carve\Ast\Node\Document $view The view before the transforms, where the heading shift's
     *   loss is located.
     *
     * @return \MarkupCarve\Carve\RenderResult
     */
    private function result(
        Document $doc,
        TypedRendered $out,
        array $entries,
        int $suppressed,
        ?string $source,
        Document $view,
    ): RenderResult {
        $losses = new TypedRenderLosses($this->opts, $out->losses, $view, $this->includeSources);
        $counted = $losses->counted($out->losses);
        $located = $this->copies === null
            ? $losses->diagnostics($doc, $counted, $source)
            : $this->copies->located($losses, $doc, $counted, $source);
        foreach ($counted as $i => $loss) {
            // The engine names the heading the shift raised in the view before the transforms.
            if ($this->opts->headingShift !== 0 && $loss->code === HeadingShift::CODE) {
                $located[$i] = $losses->diagnostics($view, [$loss], $source)[0];
            }
        }
        array_push($entries, ...$located);

        $this->facts->escapedRawHtml = $out->escapedRaw;

        return (new StrictLosses($this->opts))->record($out->html, $entries, $suppressed);
    }

    /**
     * The transform calls of the last source whose typed parse refused a claim after its claims ran, for the engine path.
     */
    public function claimReplay(): ?ClaimReplay
    {
        return $this->claimReplay;
    }

    /**
     * The include answers of the last source render that took the engine path after its typed parse asked them.
     */
    public function includeReplay(): ?IncludeReplay
    {
        return $this->includeReplay;
    }

    /**
     * The registered transforms, then the given ones; null when one still edits engine nodes or is no transform.
     *
     * @param array<object> $given
     *
     * @return array<\MarkupCarve\Carve\Extension\DocumentTransform>|null
     */
    private function transforms(array $given): ?array
    {
        $all = [];
        foreach ($this->opts->extensions as $extension) {
            if ($extension->documentTransform !== null) {
                $all[] = new DocumentTransform($extension->name, $extension->documentTransform);
            }
        }
        foreach ($given as $transform) {
            if (!$transform instanceof DocumentTransform) {
                return null;
            }
            $all[] = $transform;
        }

        return $all;
    }

    /**
     * An unchanged `parse()` result resolved with the heading ids of the options is its own render view, unless a
     * renderer of the options claims one of its extension nodes.
     */
    private function unchanged(Document $doc): ?Document
    {
        $origin = TypedSources::origin($doc);
        if (
            $origin?->headingIds === null || $origin->headingIds !== $this->opts->headingIds || $origin->includes
            || ($origin->snippets && $this->holdsUses($doc)) || ($origin->source !== null && $this->tooLong($origin->source))
            // C2-H-208: the view of a shifted render holds the shifted headings.
            || $this->opts->headingShift !== 0
            // C2-X-032: the parse resolved the fallback of a node whose slots the render resolves.
            || $this->extensionView?->rendersAny($doc) === true
        ) {
            return null;
        }

        return $doc;
    }

    /**
     * Under `sourceLines` a captioned block of a parse starts on its own line (C2-H-062); a view that copied the parse's
     * nodes finds them by their offsets.
     */
    private function ownLinesOf(?OwnLines $ownLines, Document $view, Document $parsed): ?OwnLines
    {
        return $ownLines === null || $view === $parsed || !$this->opts->sourceLines ? $ownLines : $ownLines->along($view);
    }

    private function holdsUses(Document $doc): bool
    {
        // A parse that saw no snippet definition or use holds none.
        if (TypedSources::origin($doc)?->snippets === false) {
            return false;
        }
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof SnippetUse) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-H-163: a source past the profile's length bound is the engine path's to refuse.
     */
    private function tooLong(string $source): bool
    {
        $max = Profile::maxLength($this->opts->profile);

        return $max !== null && strlen($source) > $max;
    }

    /**
     * C2-X-054, C2-X-055: each transform gets a copy of the view; a failed transform leaves the view as it was.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyCarriers|null $carriers The carriers of the view's copies.
     *
     * @return array{\MarkupCarve\Carve\Ast\Node\Document|null, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>}
     *   The final view, or null when no transform changed it, and the failures.
     */
    private function apply(Document $view, array $transforms, ?TypedCopyCarriers $carriers): array
    {
        $changedView = false;
        $entries = [];
        $beforeIds = null;
        $this->unexpanded = new TypedUnexpandedSnippets($view);
        $this->snippetNodes = false;
        foreach ($transforms as $i => $transform) {
            try {
                $changed = $this->run($i, $transform, $view);
                if ($changed === $view) {
                    continue;
                }
                $beforeIds ??= $this->authoredIds($view);
                $afterIds = $this->authoredIds($changed, $carriers?->follower());
                $snippetNodes = $this->walkedSnippetNodes;
                foreach ($afterIds as $id => $count) {
                    if ($count > 1 && $count > ($beforeIds[$id] ?? 0)) {
                        throw new UnexpectedValueException('document transform duplicated an authored id');
                    }
                }
                $json = TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($changed));
                TreeReader::check($json, $this->readerOptions(), $this->usesExpanded ? new TreeDepth($view) : null);
                $carriers?->follow($view, $changed);
                $view = $changed;
                $changedView = true;
                $beforeIds = $afterIds;
                $this->snippetNodes = $snippetNodes;
            } catch (UnsupportedNode $refused) {
                throw $refused;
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
     * The transforms for the engine path when it takes over after a transform ran here: each transform that ran gives
     * what it gave here, so no host callback runs twice. Null when none ran.
     *
     * @return array<\MarkupCarve\Carve\Extension\DocumentTransform>|null
     */
    public function replayed(): ?array
    {
        return $this->ran ? $this->replayed : null;
    }

    /**
     * @throws \Throwable What the transform threw.
     */
    private function run(int $at, DocumentTransform $transform, Document $view): Document
    {
        $this->ran = true;
        $run = (new CoreFallback())->inRender($transform->transform, $this->opts);
        try {
            $result = match (true) {
                $run instanceof ScopedViewTransform => $run->transformIn(
                    $view,
                    // C2-N-053: a scoped transform looks a key up in the file of its use (EXT-153).
                    new TypedIncludeScope($view),
                    new ViewTypography($this->opts->smartTypography, $this->opts->quotes),
                ),
                $run instanceof EngineViewTransform
                    => $run->checked($view, $this->readerOptions(), $this->source, $this->adopt(...)),
                default => $run->transform($view),
            };
        } catch (Throwable $thrown) {
            $this->replayed[$at] = new DocumentTransform($transform->name, new ReplayedViewTransform($view, $thrown));

            throw $thrown;
        }
        $this->replayed[$at] = new DocumentTransform($transform->name, new ReplayedViewTransform($view, $result));

        return $result;
    }

    private function adopt(SnippetDefinition $definition): void
    {
        $this->unexpanded?->adopt($definition);
    }

    /**
     * The extensions the tree check admits, as `TreeReader` reads them.
     *
     * @return array{}|array{extensions: array<int|string, \MarkupCarve\Carve\Extension\ExtensionDefinition|string>}
     */
    private function readerOptions(): array
    {
        if ($this->opts->extensions === []) {
            return [];
        }
        $list = $this->opts->extensions;
        foreach ($this->opts->extensions as $definition) {
            $list[$definition->name] = $definition->version;
        }

        return ['extensions' => $list];
    }

    /**
     * How often each authored id occurs in the nodes the render walks.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param (\Closure(object): void)|null $visit Takes each node of the walk.
     *
     * @return array<string, int>
     */
    private function authoredIds(Document $doc, ?Closure $visit = null): array
    {
        $counts = [];
        // Metadata, which this walk does not enter, may hold a use too.
        $this->walkedSnippetNodes = $doc->metadata !== null;
        $pending = $doc->children;
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($visit !== null) {
                $visit($node);
            }
            // C2-N-090: a definition renders nothing, so its ids take no place; a use is written as its spelling.
            if ($node instanceof SnippetDefinition || $node instanceof SnippetUse) {
                $this->walkedSnippetNodes = true;

                continue;
            }
            if (!$this->walkedSnippetNodes && property_exists($node, 'metadata') && $node->metadata !== null) {
                $this->walkedSnippetNodes = true;
            }
            [$attrs, $children] = $this->viewChildrenOf($node, $this->opts->rendered !== []);
            if ($attrs instanceof Attributes && $attrs->id !== null) {
                $counts[$attrs->id] = ($counts[$attrs->id] ?? 0) + 1;
            }
            array_push($pending, ...$children);
        }

        return $counts;
    }

    /**
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $all
     */
    private function scoped(array $all): bool
    {
        foreach ($all as $transform) {
            if ($transform->transform instanceof ScopedViewTransform) {
                return true;
            }
        }

        return false;
    }

    private function holdsOwnScope(Document $view): bool
    {
        if (TypedSources::origin($view)?->includes === false) {
            return false;
        }
        foreach ((new NodeWalker($view))->walk() as $node) {
            if ($node instanceof IncludeNode && $node->children !== null && $this->definesOwn($node->children)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-N-053: an expanded include whose blocks define a key resolves its uses in a scope of its own, which only the
     * engine path keeps.
     *
     * @param array<object> $children
     */
    private function definesOwn(array $children): bool
    {
        foreach ($children as $child) {
            if ($child instanceof LinkReferenceDefinition || $child instanceof Footnote || $child instanceof AbbreviationDef) {
                return true;
            }
        }

        return false;
    }

    /**
     * The losses of the uses the view's expansion refused, or null where the changed view takes the engine path. The
     * losses of the render are then located as the engine locates those of a view of copies.
     *
     * @return array<\MarkupCarve\Carve\Html\RenderLoss>|null
     */
    private function expansionLosses(?TypedMarkdownSnippets $expansion, ?Document $expanded, Document $view, Document $tree): ?array
    {
        if ($expansion === null || $expanded === null) {
            return null;
        }
        $this->carriers = $expansion->carriers;
        $this->copies = new TypedViewCopies($tree);

        return $this->copies->losses($expansion, $expanded, $view);
    }
}

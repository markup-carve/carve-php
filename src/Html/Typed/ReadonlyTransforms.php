<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ReplayedViewTransform;
use MarkupCarve\Carve\Extension\View\ScopedViewTransform;
use MarkupCarve\Carve\Extension\View\ViewTypography;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\RenderResult;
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

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document|string $input
     * @param array<object> $transforms
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     * @param \MarkupCarve\Carve\Generated\Option\PhpRender|null $host
     *
     * @return \MarkupCarve\Carve\RenderResult|null
     */
    public function of(Document|string $input, array $transforms, ?TypedOptions $options, ?PhpRender $host): ?RenderResult
    {
        $this->opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);
        $host?->apply($this->opts);
        // C2-X-032: an extension node a renderer claims is walked through its view, as the renderer walks it.
        $this->extensionView = $this->opts->rendered === [] ? null : new TypedExtensionView($this->opts->rendered);
        $all = $this->transforms($transforms);
        $renderer = new TypedHtmlRenderer($this->opts, true);
        if (
            $all === null || !$renderer->supports() || $this->opts->headingShift !== 0 || $this->opts->includeResolver !== null
            || $this->omitsHeadings()
        ) {
            return null;
        }
        $ownLines = null;
        $view = is_string($input) ? $this->parsed($input, $ownLines) : $this->unchanged($input);
        if ($view === null || $this->holdsRefusedKinds($view->children)) {
            return null;
        }
        $this->replayed = $all;
        try {
            [$final, $entries] = $this->apply($view, $all);
        } catch (UnsupportedNode) {
            return null;
        }
        try {
            $resolution = $final === null ? null : (new TypedViewResolver($this->opts))->resolve($final);
        } catch (UnsupportedNode) {
            return null;
        }
        $out = $renderer->renderLogged($final ?? $view, false, true, $ownLines, false, $resolution);

        $source = is_string($input) ? $input : TypedSources::origin($input)?->source;

        return $out === null ? null : $this->result($final ?? $view, $out, $entries, $source);
    }

    /**
     * The transform failures, then the render losses, capped once (C2-H-205); under `strictLosses` a counted loss
     * empties the HTML.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param \MarkupCarve\Carve\Html\Typed\TypedRendered $out
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param string|null $source
     *
     * @return \MarkupCarve\Carve\RenderResult
     */
    private function result(Document $doc, TypedRendered $out, array $entries, ?string $source): RenderResult
    {
        $losses = new TypedRenderLosses($this->opts);
        $counted = $losses->counted($out->losses);
        if ($counted !== []) {
            $entries = [...$entries, ...$losses->diagnostics($doc, $counted, $source)];
        }
        [$entries, $suppressed] = Cap::apply($entries, $this->opts, true);

        return new RenderResult($this->opts->strictLosses && $counted !== [] ? '' : $out->html, $entries, $suppressed);
    }

    /**
     * C2-H-177: a heading use a transform froze keeps its authored spelling under a profile without headings, which the
     * engine renderer writes.
     */
    private function omitsHeadings(): bool
    {
        return $this->opts->profile !== RenderProfile::Full
            && !(new Profile($this->opts->profile, new RenderLog()))->allowsBlockType('heading');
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
        foreach ($all as $transform) {
            if ($transform->transform instanceof EngineViewTransform) {
                return null;
            }
        }

        return $all;
    }

    /**
     * The view of Carve source: its typed parse with positions, which a transform may read. A parse entry names a node
     * of the parse, which a changed view does not hold, so a source with one takes the engine path.
     */
    private function parsed(string $source, ?OwnLines &$ownLines): ?Document
    {
        $parse = new TypedParse($this->opts, true);
        if ($this->tooLong($source) || !$parse->takes($source)) {
            return null;
        }
        $ownLines = $this->opts->sourceLines ? new OwnLines() : null;
        $parsed = $parse->parse($source, true, $ownLines);
        $origin = TypedSources::origin($parsed->tree);
        if ($parsed->diagnostics !== [] || $parsed->suppressedDiagnostics !== 0 || $origin === null || $origin->snippets) {
            return null;
        }

        return $parsed->tree;
    }

    /**
     * An unchanged `parse()` result resolved with the heading ids of the options is its own render view.
     */
    private function unchanged(Document $doc): ?Document
    {
        $origin = TypedSources::origin($doc);
        if (
            $origin?->headingIds === null || $origin->headingIds !== $this->opts->headingIds || $origin->includes
            || $origin->snippets || ($origin->source !== null && $this->tooLong($origin->source))
        ) {
            return null;
        }

        return $doc;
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
     * @param \MarkupCarve\Carve\Ast\Generated\Document $view
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $transforms
     *
     * @return array{\MarkupCarve\Carve\Ast\Generated\Document|null, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>}
     *   The final view, or null when no transform changed it, and the failures.
     */
    private function apply(Document $view, array $transforms): array
    {
        $changedView = false;
        $entries = [];
        $beforeIds = null;
        foreach ($transforms as $i => $transform) {
            try {
                $changed = $this->run($i, $transform, $view);
                if ($changed === $view) {
                    continue;
                }
                $beforeIds ??= $this->authoredIds($view);
                $afterIds = $this->authoredIds($changed);
                foreach ($afterIds as $id => $count) {
                    if ($count > 1 && $count > ($beforeIds[$id] ?? 0)) {
                        throw new UnexpectedValueException('document transform duplicated an authored id');
                    }
                }
                TreeReader::check(TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($changed)), $this->readerOptions());
                $view = $changed;
                $changedView = true;
                $beforeIds = $afterIds;
            } catch (UnsupportedNode $refused) {
                throw $refused;
            } catch (Throwable) {
                $entries[] = new Diagnostic(
                    'extension-transform-failed',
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
        try {
            $result = $transform->transform instanceof ScopedViewTransform
                ? $transform->transform->transformIn($view, null, new ViewTypography($this->opts->smartTypography, $this->opts->quotes))
                : $transform->transform->transform($view);
        } catch (Throwable $thrown) {
            $this->replayed[$at] = new DocumentTransform($transform->name, new ReplayedViewTransform($view, $thrown));

            throw $thrown;
        }
        $this->replayed[$at] = new DocumentTransform($transform->name, new ReplayedViewTransform($view, $result));

        return $result;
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
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode A kind only the engine path walks.
     *
     * @return array<string, int>
     */
    private function authoredIds(Document $doc): array
    {
        $counts = [];
        $pending = $doc->children;
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($this->resolvedAgain($node)) {
                throw new UnsupportedNode();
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
     * The kinds the engine expands again on a changed view, which the readonly renderer reads as the parse expanded
     * them: snippets and includes. TypedViewResolver derives every other result again.
     */
    private function resolvedAgain(object $node): bool
    {
        return $node instanceof SnippetUse || $node instanceof SnippetDefinition || $node instanceof IncludeNode;
    }

    /**
     * A view that holds a kind resolved again takes the engine path before any transform runs.
     *
     * @param array<object> $nodes
     */
    private function holdsRefusedKinds(array $nodes): bool
    {
        try {
            $pending = $nodes;
            while ($pending !== []) {
                $node = array_pop($pending);
                if ($this->resolvedAgain($node)) {
                    return true;
                }
                array_push($pending, ...$this->viewChildrenOf($node, $this->opts->rendered !== [])[1]);
            }
        } catch (UnsupportedNode) {
            return true;
        }

        return false;
    }
}

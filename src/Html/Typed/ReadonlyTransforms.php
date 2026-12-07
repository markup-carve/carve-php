<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Diagnostics\Cap;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ReplayedViewTransform;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\Profile;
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
 * Null sends the call to the engine path. Everything that decides it is checked before a transform runs, except a
 * render loss and a changed view whose heading ids the readonly renderer cannot derive again; only those run the
 * transforms a second time on the engine path.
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
            : $options->toInternalFor(['parse', 'resolve', 'render']);
        $host?->apply($this->opts);
        $all = $this->transforms($transforms);
        $renderer = new TypedHtmlRenderer($this->opts, true);
        if ($all === null || !$renderer->supports() || $this->opts->headingShift !== 0 || $this->opts->includeResolver !== null) {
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
        $html = $renderer->render($final ?? $view, false, true, $ownLines, false, $final !== null);
        if ($html === null) {
            return null;
        }
        [$entries, $suppressed] = Cap::apply($entries, $this->opts, true);

        return new RenderResult($html, $entries, $suppressed);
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
                    'warning',
                    Channel::RenderLoss->value,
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
            $result = $transform->transform->transform($view);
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
            [$attrs, $children] = $this->kidsOf($node);
            if ($attrs instanceof Attributes && $attrs->id !== null) {
                $counts[$attrs->id] = ($counts[$attrs->id] ?? 0) + 1;
            }
            array_push($pending, ...$children);
        }

        return $counts;
    }

    /**
     * C2-X-032: an extension node no renderer claims is walked through its fallback.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function kidsOf(object $node): array
    {
        if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
            if ($this->opts->rendered !== [] || $node->fallback === null) {
                throw new UnsupportedNode();
            }

            return [$node->attrs, $node->fallback];
        }

        return $this->childrenOf($node);
    }

    /**
     * The kinds the engine resolves again on a changed view, which the readonly renderer reads as the parse resolved
     * them: notes, caption numbers and cross-references (order and targets), references and definitions (the targets
     * and abbreviations they decide), snippets and includes.
     */
    private function resolvedAgain(object $node): bool
    {
        return ($node instanceof Link || $node instanceof Image) && $node->key !== null
            || $node instanceof Footnote || $node instanceof Xref || $node instanceof CaptionNumber
            || $node instanceof LinkReferenceDefinition
            || $node instanceof AbbreviationDef || $node instanceof SnippetUse || $node instanceof SnippetDefinition
            || $node instanceof IncludeNode;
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
                array_push($pending, ...$this->kidsOf($node)[1]);
            }
        } catch (UnsupportedNode) {
            return true;
        }

        return false;
    }
}

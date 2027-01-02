<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\OpaqueHtml;
use MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup;
use MarkupCarve\Carve\Html\Typed\Diff\DiffProfileForm;
use MarkupCarve\Carve\Html\Typed\Diff\TypedDiffRenderer;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Options as TypedOptions;
use WeakMap;

/**
 * C2-H-219: `renderDiff` of two trees, read from the readonly nodes of their render views.
 *
 * @internal
 */
final class ReadonlyDiff
{
    /**
     * @throws \MarkupCarve\Carve\CarveRenderError C2-T-080: with the losses of `render()` of the tree that lost content.
     *
     * @return string|null Null for the engine path.
     */
    public function of(Document $before, Document $after, ?TypedOptions $options): ?string
    {
        try {
            return $this->diff($before, $after, $options);
        } catch (CarveRenderError $error) {
            if ($error->diagnostics === []) {
                (new ReadonlyHtml())->refuse($after, $options);
                // Only content of the old tree was lost.
                (new ReadonlyHtml())->refuse($before, $options);
            }

            throw $error;
        }
    }

    /**
     * @return string|null Null for the engine path.
     */
    private function diff(Document $before, Document $after, ?TypedOptions $options): ?string
    {
        $opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);
        $views = new ReadonlyRenderView();
        $opts->typedCodeBlockRenderer = $this->once($opts->typedCodeBlockRenderer);
        $next = new TypedHtmlRenderer($opts);
        if (!$next->supports()) {
            // The same tree twice writes what `render()` writes, which keeps the roundtrip carriers of the copies a transform
            // rebuilt. A transform may read the positions, so trees that differ there are not the same.
            $transforms = new RegisteredTransforms();

            return $transforms->apply($options) && $this->same($before, $after)
                ? $transforms->html($after, $options, null) : null;
        }
        $before = $views->diffView($before, $opts);
        $after = $before === null ? null : $views->diffView($after, $opts);
        if ($before === null || $after === null) {
            return null;
        }
        $markup = new DiffMarkup();
        $opts->opaque = new OpaqueHtml();
        $old = new TypedHtmlRenderer($this->oldOptions($opts, $markup));
        try {
            // C2-H-219: the trees are compared in the form the profile writes them (C2-H-165).
            $oldForm = (new DiffProfileForm($old))->of($before, false);
            $nextForm = (new DiffProfileForm($next))->of($after, true);
        } catch (UnsupportedNode) {
            return null;
        }

        return (new TypedDiffRenderer($oldForm, $nextForm, $old, $next, $markup, $before, $after))->render();
    }

    private function same(Document $before, Document $after): bool
    {
        if ($before === $after) {
            return true;
        }
        $json = json_encode($before, depth: DeepJson::DEPTH);

        return $json !== false && $json === json_encode($after, depth: DeepJson::DEPTH);
    }

    /**
     * C2-H-206: the host renders each code block of a tree once, though the diff writes a block alone and with its tree.
     * The default HTML differs between those by the source line, so the one inside the host's answer is exchanged.
     */
    private function once(?Closure $host): ?Closure
    {
        if ($host === null) {
            return null;
        }
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node\CodeBlock, array{string|null, string}> $written */
        $written = new WeakMap();

        return static function (CodeBlock $node, string $default) use ($host, $written): ?string {
            if (!isset($written[$node])) {
                $html = $host($node, $default);
                if ($html !== null && !is_string($html)) {
                    throw new CarveOptionError('codeBlockRenderer', 'returned a value that is neither text nor nothing');
                }
                $written[$node] = [$html, $default];
            }

            [$html, $first] = $written[$node];

            return $html === null || $first === $default ? $html : str_replace($first, $default, $html);
        };
    }

    /**
     * C2-H-222: an old-only region writes no raw HTML, carriers or source lines, and host HTML as text.
     */
    private function oldOptions(Options $opts, DiffMarkup $markup): Options
    {
        $old = clone $opts;
        $old->rawHtml = false;
        $old->roundtrip = false;
        $old->sourceLines = false;
        $host = $opts->typedCodeBlockRenderer;
        if ($host !== null) {
            $old->typedCodeBlockRenderer = static function (CodeBlock $node, string $default) use ($host, $markup): ?string {
                $html = $host($node, $default);

                return is_string($html) ? $markup->escapeHost($html) : null;
            };
        }

        return $old;
    }
}

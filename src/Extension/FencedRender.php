<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Node;
use function is_string;

/**
 * The diagram fences (`carve.fencedRender.<word>`): the fence body goes to a client library as text, or
 * as JSON in a script element; a host `build` function registers the static channel (C2-X-052).
 */
final class FencedRender
{
    /**
     * The qualified name of one claimed fence word.
     */
    public static function name(string $word): string
    {
        return 'carve.fencedRender.' . $word;
    }

    /**
     * @param array<string>|string $language Fence language word(s) this instance claims.
     * @param string|null $cssClass Class on the output element. Default: the first `language` word.
     * @param string|null $tag `pre` or `div`. Default `div` in json mode, else `pre`.
     * @param \MarkupCarve\Carve\Extension\FenceContent $contentMode
     * @param bool $wrapInFigure
     * @param string|null $figureClass Default `{cssClass}-figure`.
     * @param string|null $label Accessible name written with `role="img"`. Default the css class; `''` writes neither.
     * @param (\Closure(string): string)|null $build Diagram source in, self-contained HTML out, for static mode; written
     *   unchanged (C2-X-086).
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function bundle(
        array|string $language,
        ?string $cssClass = null,
        ?string $tag = null,
        FenceContent $contentMode = FenceContent::Text,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        $words = array_values(array_filter(is_string($language) ? [$language] : $language, static fn (string $w): bool => $w !== ''));
        if ($words === []) {
            throw new CarveOptionError('fenced_render', 'fencedRender requires at least one non-empty language word', below: '/language');
        }
        $cssClass ??= $words[0];
        $tag ??= $contentMode === FenceContent::Json ? 'div' : 'pre';
        $figureClass ??= $cssClass . '-figure';
        $label ??= $cssClass;
        $figure = static fn (Element $element, RenderHost $host): OutputNode => $wrapInFigure && !$host->captioned
            ? new Element('figure', [new Attribute('class', $figureClass)], [$element]) : $element;
        // C2-X-086: the code text escaped as `&` and `<` only, and the JSON script element, are raw output.
        $render = static function (TypedNode $node, RenderHost $host) use ($contentMode, $tag, $figure, $cssClass, $label): OutputNode {
            $source = self::source($node);
            $body = $contentMode === FenceContent::Json
                ? '<script type="application/json">' . str_replace('</', '<\\/', $source) . '</script>'
                : str_replace(['&', '<'], ['&amp;', '&lt;'], $source);

            return $figure(new Element($tag, self::attributes($node, $host, $cssClass, $label), [new Raw($body)]), $host);
        };
        // A `<div>` in static mode: the output is a rendered image, not source text.
        $static = $build === null ? null : static fn (TypedNode $node, RenderHost $host): OutputNode => $figure(
            new Element('div', self::attributes($node, $host, $cssClass, $label), [new Raw($build(self::source($node)))]),
            $host,
        );
        $definitions = [];
        foreach ($words as $word) {
            $definitions[] = new ExtensionDefinition(
                self::name($word),
                '1',
                matcher: new Matcher(BlockExtensionForm::Fence, $word),
                transform: new ClosureTransform(self::transform(...)),
                renderer: new ClosureRenderer($render),
                buildTimeRenderer: $static === null ? null : new ClosureRenderer($static),
                trustedRaw: true,
            );
        }

        return new Bundle($definitions);
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?TypedNode
    {
        return $claim->form === BlockExtensionForm::Fence ? (new FenceExtension(self::name($claim->name), 'text/plain'))->of($claim) : null;
    }

    /**
     * C2-X-035: the attributes live on the extension node, so the fallback does not repeat them.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function bareFallback(Node $node): Node
    {
        $copy = Extensions::copy($node);
        unset($copy->f['attrs']);

        return $copy;
    }

    /**
     * The fence body without its final line break, as the client libraries read it.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function source(TypedNode $node): string
    {
        $item = $node instanceof BlockExtension ? $node->payload[0] ?? null : null;
        $value = $item === null ? null : json_decode($item->value->json, false, 512, JSON_THROW_ON_ERROR);
        $value = is_string($value) ? $value : '';

        return str_ends_with($value, "\n") ? substr($value, 0, -1) : $value;
    }

    /**
     * The css class ahead of the author's classes; `role="img"` never without a name, the author's own winning. A
     * source title the author did not set comes first, written empty for `attributes()` to fill.
     */
    private static function named(BlockExtension $node, string $cssClass, string $label, bool $title): BlockExtension
    {
        $attrs = $node->attrs;
        $authoredName = AuthorAttrs::value($attrs, 'aria-label') !== null || AuthorAttrs::value($attrs, 'aria-labelledby') !== null;
        $pairs = $title ? [['title', '']] : [];
        $pairs = [...$pairs, ...$attrs->keyValues ?? []];
        if (AuthorAttrs::value($attrs, 'role') === null && ($authoredName || $label !== '')) {
            $pairs[] = ['role', 'img'];
        }
        if ($label !== '' && !$authoredName) {
            $pairs[] = ['aria-label', $label];
        }

        return $node->withAttrs(new Attributes($attrs?->id, [$cssClass, ...$attrs->classes ?? []], $pairs === [] ? null : $pairs));
    }

    /**
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    private static function attributes(TypedNode $node, RenderHost $host, string $cssClass, string $label): array
    {
        if (!$node instanceof BlockExtension) {
            return [];
        }
        $title = $node->source?->title;
        if ($title === null || AuthorAttrs::value($node->attrs, 'title') !== null) {
            return $host->attributes(self::named($node, $cssClass, $label, false), AttributeMode::Block);
        }

        // The source title is plain text. Place it through the host, then fill its value without URL filtering.
        return array_map(
            static fn (Attribute $a): Attribute => $a->name === 'title' && $a->value === '' ? new Attribute('title', $title) : $a,
            $host->attributes(self::named($node, $cssClass, $label, true), AttributeMode::Block),
        );
    }

    /**
     * The `mermaid` preset; the parameters are those of `bundle()`.
     */
    public static function mermaid(
        ?string $cssClass = null,
        ?string $tag = null,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        return self::bundle('mermaid', $cssClass, $tag, FenceContent::Text, $wrapInFigure, $figureClass, $label, $build);
    }

    /**
     * The `d2` preset; the parameters are those of `bundle()`.
     */
    public static function d2(
        ?string $cssClass = null,
        ?string $tag = null,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        return self::bundle('d2', $cssClass, $tag, FenceContent::Text, $wrapInFigure, $figureClass, $label, $build);
    }

    /**
     * The `dot, graphviz` preset; the parameters are those of `bundle()`.
     */
    public static function graphviz(
        ?string $cssClass = null,
        ?string $tag = null,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        $class = $cssClass ?? 'graphviz';

        return self::bundle(['dot', 'graphviz'], $class, $tag, FenceContent::Text, $wrapInFigure, $figureClass, $label, $build);
    }

    /**
     * The `wavedrom` preset; the parameters are those of `bundle()`.
     */
    public static function wavedrom(
        ?string $cssClass = null,
        ?string $tag = null,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        return self::bundle('wavedrom', $cssClass, $tag, FenceContent::Text, $wrapInFigure, $figureClass, $label, $build);
    }

    /**
     * The `abc` preset; the parameters are those of `bundle()`.
     */
    public static function abc(
        ?string $cssClass = null,
        ?string $tag = null,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        return self::bundle('abc', $cssClass, $tag, FenceContent::Text, $wrapInFigure, $figureClass, $label, $build);
    }

    /**
     * The `plantuml, puml` preset; the parameters are those of `bundle()`.
     */
    public static function plantuml(
        ?string $cssClass = null,
        ?string $tag = null,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        $class = $cssClass ?? 'plantuml';

        return self::bundle(['plantuml', 'puml'], $class, $tag, FenceContent::Text, $wrapInFigure, $figureClass, $label, $build);
    }

    /**
     * The `vega-lite` preset; the parameters are those of `bundle()`.
     */
    public static function vegaLite(
        ?string $cssClass = null,
        ?string $tag = null,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        return self::bundle('vega-lite', $cssClass, $tag, FenceContent::Json, $wrapInFigure, $figureClass, $label, $build);
    }

    /**
     * The `chart` preset; the parameters are those of `bundle()`.
     */
    public static function chart(
        ?string $cssClass = null,
        ?string $tag = null,
        bool $wrapInFigure = false,
        ?string $figureClass = null,
        ?string $label = null,
        ?Closure $build = null,
    ): Bundle {
        return self::bundle('chart', $cssClass, $tag, FenceContent::Json, $wrapInFigure, $figureClass, $label, $build);
    }

    /**
     * Every diagram preset; `$builders` maps a preset's css class (`mermaid`, `d2`, `graphviz`, `wavedrom`, `abc`,
     * `plantuml`, `vega-lite`, `chart`) to its build-time renderer.
     *
     * @param array<string, \Closure(string): string> $builders
     */
    public static function presets(array $builders = []): Bundle
    {
        return Bundle::merge(
            self::mermaid(build: $builders['mermaid'] ?? null),
            self::d2(build: $builders['d2'] ?? null),
            self::graphviz(build: $builders['graphviz'] ?? null),
            self::wavedrom(build: $builders['wavedrom'] ?? null),
            self::abc(build: $builders['abc'] ?? null),
            self::plantuml(build: $builders['plantuml'] ?? null),
            self::vegaLite(build: $builders['vega-lite'] ?? null),
            self::chart(build: $builders['chart'] ?? null),
        );
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Generated\Option\RenderMode;

/**
 * Provisional. `::: details "Title"` as a native disclosure (`carve.details`); static mode writes it expanded.
 */
final class Details
{
    public static function bundle(): Bundle
    {
        $render = static function (TypedNode $node, RenderHost $host): string {
            return self::disclosure($node, $host, $host->label('details', 'Details'));
        };

        return new Bundle([self::definition('carve.details', 'details', $render, $render)]);
    }

    /**
     * The definition of a titled div with the slots `title` and `body`.
     *
     * @param string $name
     * @param string $source
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Extension\RenderHost): string $render
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Extension\RenderHost): string $static
     *
     * @return \MarkupCarve\Carve\Extension\ExtensionDefinition
     */
    public static function definition(string $name, string $source, Closure $render, Closure $static): ExtensionDefinition
    {
        return new ExtensionDefinition(
            $name,
            '1',
            ['title', 'body'],
            matcher: ['form' => 'div', 'name' => $source],
            transform: new ClosureTransform(static function (Claim $claim) use ($name): ?BlockExtension {
                $div = $claim->typedNode();
                if ($claim->form !== 'div' || !$div instanceof Div) {
                    return null;
                }
                $title = $div->title ?? [];
                $slots = [];
                foreach (['title' => $title, 'body' => $div->children] as $slot => $list) {
                    $slots[$slot] = array_values(array_filter($list, static fn (object $n): bool => $n instanceof TypedNode));
                }

                return new BlockExtension([], $name, self::titledFallback($title, $div->children), '1', slots: new NodeSlots($slots));
            }),
            renderer: new ClosureRenderer($render),
            buildTimeRenderer: new ClosureRenderer($static),
        );
    }

    /**
     * C2-X-042 precedent: the title as a `strong` paragraph, then the body.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $title
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent> $body
     *
     * @return array<int, \MarkupCarve\Carve\Ast\BlockContent>
     */
    public static function titledFallback(array $title, array $body): array
    {
        return $title === [] ? $body : [new Paragraph([new Strong($title)]), ...$body];
    }

    /**
     * Writes `head`, `inner` and the body one level in, then `tail`; the body is rendered at its actual depth.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @param string $head
     * @param string $inner
     * @param array<\MarkupCarve\Carve\Ast\Node> $body
     * @param string $tail
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     */
    public static function container(
        string $head,
        string $inner,
        array $body,
        string $tail,
        RenderHost $host,
    ): string {
        $pad = str_repeat('  ', $host->blockDepth);
        $html = ($host->blocks)($body, $host->blockDepth + 1);

        return $head . "\n" . $pad . '  ' . $inner
            . ($html === '' ? '' : "\n" . $html)
            . "\n" . $pad . $tail;
    }

    /**
     * The authored attributes with an optional first class, then the generated source line of the node.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function attrs(TypedNode $node, ?Attributes $attrs, RenderHost $host, ?string $base = null): string
    {
        return AuthorAttrs::write($base === null ? $attrs : AuthorAttrs::withClass($attrs, $base), $host)
            . $host->attributes($node, true, true);
    }

    /**
     * The disclosure element of a titled div; `open` is added in static mode unless authored.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function disclosure(TypedNode $node, RenderHost $host, string $label, ?string $base = null): string
    {
        if (!$node instanceof BlockExtension) {
            return '';
        }
        $slots = $node->slots->items ?? [];
        $summary = $slots['title'] ?? $slots['summary'] ?? [];
        $text = $summary === [] ? '' : trim(($host->inlines)($summary));
        $authoredOpen = AuthorAttrs::value($node->attrs, 'open') !== null;
        $open = $host->mode === RenderMode::Static->value && !$authoredOpen ? ' open' : '';

        return self::container(
            '<details' . $open . self::attrs($node, $node->attrs, $host, $base) . '>',
            '<summary>' . ($text === '' ? RenderHost::escapeText($label) : $text) . '</summary>',
            $slots['body'] ?? [],
            '</details>',
            $host,
        );
    }
}

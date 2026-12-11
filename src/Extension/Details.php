<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Option\RenderMode;

/**
 * `::: details "Title"` as a native disclosure (`carve.details`); static mode writes it expanded.
 */
final class Details
{
    public static function bundle(): Bundle
    {
        $render = static function (TypedNode $node, RenderHost $host): OutputNode {
            return self::disclosure($node, $host, $host->labels['carve.details'] ?? 'Details');
        };

        return new Bundle([self::definition('carve.details', 'details', $render, $render)]);
    }

    /**
     * The definition of a titled div with the slots `title` and `body`.
     *
     * @internal
     *
     * @param string $name
     * @param string $source
     * @param \Closure $render `(Ast\Node, RenderHost): Output\OutputNode`.
     * @param \Closure $static `(Ast\Node, RenderHost): Output\OutputNode`, the build-time renderer.
     *
     * @return \MarkupCarve\Carve\Extension\ExtensionDefinition
     */
    public static function definition(string $name, string $source, Closure $render, Closure $static): ExtensionDefinition
    {
        return new ExtensionDefinition(
            $name,
            '1',
            ['title', 'body'],
            matcher: new Matcher(BlockExtensionForm::Div, $source),
            transform: new ClosureTransform(static function (Claim $claim) use ($name): ?BlockExtension {
                $div = $claim->typedNode();
                if ($claim->form !== BlockExtensionForm::Div || !$div instanceof Div) {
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
     * Writes `head`, `inner` and the body one level in, then the end of `head`; the body is rendered at its actual
     * depth.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @param \MarkupCarve\Carve\Extension\Output\Element $head
     * @param \MarkupCarve\Carve\Extension\Output\OutputNode $inner
     * @param array<\MarkupCarve\Carve\Ast\Node> $body
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     */
    public static function container(Element $head, OutputNode $inner, array $body, RenderHost $host): Element
    {
        $pad = str_repeat('  ', $host->blockDepth);
        $blocks = $host->blocks((new ContentKinds($body))->blocks(), $host->blockDepth + 1);
        $children = [new Text("\n" . $pad . '  '), $inner];
        if ($blocks->nodes !== []) {
            $children[] = new Text("\n");
            $children[] = $blocks;
        }
        $children[] = new Text("\n" . $pad);

        return new Element($head->name, $head->attributes, $children);
    }

    /**
     * The authored attributes with an optional first class, then the generated source line of the node.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    public static function attrs(BlockExtension $node, ?Attributes $attrs, RenderHost $host, ?string $base = null): array
    {
        $attrs = $base === null ? $attrs : AuthorAttrs::withClass($attrs, $base);

        return $host->attributes($node->withAttrs($attrs), AttributeMode::Block);
    }

    /**
     * The disclosure element of a titled div; `open` is added in static mode unless authored.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function disclosure(TypedNode $node, RenderHost $host, string $label, ?string $base = null): OutputNode
    {
        if (!$node instanceof BlockExtension) {
            return new Fragment();
        }
        $slots = $node->slots->items ?? [];
        $summary = TitleInlines::trimmed($slots['title'] ?? $slots['summary'] ?? []);
        $authoredOpen = AuthorAttrs::value($node->attrs, 'open') !== null;
        $open = $host->mode === RenderMode::Static && !$authoredOpen ? [new Attribute('open', true)] : [];

        return self::container(
            new Element('details', [...$open, ...self::attrs($node, $node->attrs, $host, $base)]),
            new Element('summary', [], [$summary === [] ? new Text($label) : $host->inlines((new ContentKinds($summary))->inlines())]),
            $slots['body'] ?? [],
            $host,
        );
    }
}

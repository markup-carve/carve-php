<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;

/**
 * `:spoiler[text]` (`carve.spoiler`) and `::: spoiler "Title"` (`carve.spoilerBlock`): hidden by the host
 * stylesheet or a disclosure, revealed in static mode.
 */
final class Spoiler
{
    public static function bundle(): Bundle
    {
        $inline = new ExtensionDefinition(
            'carve.spoiler',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'spoiler'),
            transform: new ClosureTransform(self::transform(...)),
            renderer: new ClosureRenderer(
                static fn (TypedNode $node, RenderHost $host): OutputNode => self::span($node, $host, ['spoiler']),
            ),
            // Hiding means nothing offline, so static output is revealed.
            buildTimeRenderer: new ClosureRenderer(static fn (TypedNode $node, RenderHost $host): OutputNode => self::span(
                $node,
                $host,
                ['spoiler', 'spoiler-revealed'],
            )),
        );
        $block = Details::definition(
            'carve.spoilerBlock',
            'spoiler',
            static fn (TypedNode $node, RenderHost $host): OutputNode => Details::disclosure(
                $node,
                $host,
                $host->labels['carve.spoilerBlock'] ?? 'Spoiler',
                'spoiler',
            ),
            self::section(...),
        );

        return new Bundle([$inline, $block]);
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?InlineExtension
    {
        $core = $claim->typedNode();
        if ($claim->form !== InlineExtensionForm::Inline || !$core instanceof InlineExtension) {
            return null;
        }

        // C2-X-064: the renderer writes `children`, so resolution visits the content on every path (C2-X-032).
        return new InlineExtension($core->children, 'carve.spoiler', '1', fallback: $claim->fallbackInlines());
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     * @param array<string> $classes
     */
    private static function span(TypedNode $node, RenderHost $host, array $classes): OutputNode
    {
        if (!$node instanceof InlineExtension) {
            return new Fragment();
        }
        $attrs = $host->attributes($node->withAttrs(NodeAttributes::with($node->attrs, $classes)));

        return new Element('span', $attrs, [$host->inlines($node->children)]);
    }

    private static function section(TypedNode $node, RenderHost $host): OutputNode
    {
        if (!$node instanceof BlockExtension) {
            return new Fragment();
        }
        $slots = $node->slots->items ?? [];
        $summary = TitleInlines::trimmed($slots['title'] ?? $slots['summary'] ?? []);
        $title = $summary === []
            ? new Text($host->labels['carve.spoilerBlock'] ?? 'Spoiler') : $host->inlines((new ContentKinds($summary))->inlines());
        $heading = new Element('h3', [new Attribute('class', 'spoiler-title')], [$title]);
        $attrs = AuthorAttrs::withClass($node->attrs, 'spoiler-revealed');

        return Details::container(
            new Element('section', Details::attrs($node, $attrs, $host, 'spoiler')),
            $heading,
            $slots['body'] ?? [],
            $host,
        );
    }
}

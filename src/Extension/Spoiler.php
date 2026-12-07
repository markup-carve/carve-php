<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Node;

/**
 * Provisional. `:spoiler[text]` (`carve.spoiler`) and `::: spoiler "Title"` (`carve.spoilerBlock`): hidden by the host
 * stylesheet or a disclosure, revealed in static mode.
 */
final class Spoiler
{
    public static function bundle(): Bundle
    {
        $inline = new ExtensionDefinition(
            'carve.spoiler',
            '1',
            matcher: ['form' => 'inline', 'name' => 'spoiler'],
            transform: new EngineTransform(self::transform(...)),
            renderer: new ClosureRenderer(static fn (TypedNode $node, RenderHost $host): string => self::span($node, $host, ['spoiler'])),
            // Hiding means nothing offline, so static output is revealed.
            buildTimeRenderer: new ClosureRenderer(static fn (TypedNode $node, RenderHost $host): string => self::span(
                $node,
                $host,
                ['spoiler', 'spoiler-revealed'],
            )),
        );
        $block = Details::definition(
            'carve.spoilerBlock',
            'spoiler',
            static fn (TypedNode $node, RenderHost $host): string => Details::disclosure(
                $node,
                $host,
                $host->label('spoiler', 'Spoiler'),
                'spoiler',
            ),
            self::section(...),
        );

        return new Bundle([$inline, $block]);
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?Node
    {
        if ($claim->form !== 'inline') {
            return null;
        }
        $children = $claim->engineNode->children ?? [];
        $node = new Node('inline_extension', []);
        $node->f['name'] = 'carve.spoiler';
        $node->f['version'] = '1';
        $node->f['fallback'] = array_map(Extensions::copy(...), $children);

        return $node;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     * @param array<string> $classes
     */
    private static function span(TypedNode $node, RenderHost $host, array $classes): string
    {
        if (!$node instanceof InlineExtension) {
            return '';
        }

        return '<span' . AuthorAttrs::write(AuthorAttrs::withClasses($node->attrs, $classes), $host) . '>'
            . ($host->inlines)($node->fallback ?? []) . '</span>';
    }

    private static function section(TypedNode $node, RenderHost $host): string
    {
        if (!$node instanceof BlockExtension) {
            return '';
        }
        $slots = $node->slots->items ?? [];
        $summary = $slots['title'] ?? $slots['summary'] ?? [];
        $title = $summary === [] ? '' : trim(($host->inlines)($summary));
        $title = $title === '' ? RenderHost::escapeText($host->label('spoiler', 'Spoiler')) : $title;
        $heading = '<h3 class="spoiler-title">' . $title . '</h3>';
        $attrs = AuthorAttrs::withClass($node->attrs, 'spoiler-revealed');

        return Details::container(
            '<section' . Details::attrs($node, $attrs, $host, 'spoiler') . '>',
            $heading,
            $slots['body'] ?? [],
            '</section>',
            $host,
        );
    }
}

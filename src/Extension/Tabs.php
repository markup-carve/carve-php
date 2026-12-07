<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * The standard extensions `carve.tabs` and `carve.tab` (C2-X-039 to C2-X-048).
 */
final class Tabs
{
    /**
     * The two registrations; `$renderer` adds the tabs renderer to `carve.tabs` in `css` or `aria` mode.
     *
     * @param bool $renderer
     * @param string $mode
     *
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    public static function extensions(bool $renderer = false, string $mode = 'css'): array
    {
        $tab = new ExtensionDefinition('carve.tab', '1', ['title', 'body'], parent: ['name' => 'carve.tabs', 'slot' => 'tabs']);
        $tabs = new ExtensionDefinition(
            'carve.tabs',
            '1',
            ['tabs'],
            matcher: ['form' => 'div', 'name' => 'tabs'],
            transform: new EngineTransform(self::transform(...)),
            renderer: $renderer ? new TabsRenderer($mode === 'aria' ? TabsView::Aria : TabsView::Css) : null,
            buildTimeRenderer: $renderer ? new TabsRenderer(TabsView::Static) : null,
        );

        return [$tab, $tabs];
    }

    /**
     * C2-X-040 to C2-X-042: a `tabs` div whose body is one or more `tab` divs with a nonempty quoted title.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @param \MarkupCarve\Carve\Extension\Claim $claim
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    public static function transform(Claim $claim): ?Node
    {
        $body = $claim->engineNode->children ?? [];
        if ($claim->form !== 'div' || $body === []) {
            return null;
        }
        foreach ($body as $div) {
            $title = $div->f['title'] ?? null;
            if (
                $div->type !== 'div' || ($claim->sourceName)($div) !== 'tab' || !is_array($title)
                || trim(PlainText::of(PlainText::nodes($title))) === ''
            ) {
                return null;
            }
        }
        $tabs = [];
        $fallback = [];
        foreach ($body as $div) {
            $tab = self::tab($div, ($claim->divSource)($div, 'tab'));
            $tabs[] = $tab;
            foreach (PlainText::nodes($tab->f['fallback']) as $block) {
                $fallback[] = Extensions::copy($block);
            }
        }
        $node = new Node('block_extension', []);
        $node->f['name'] = 'carve.tabs';
        $node->f['version'] = '1';
        $node->f['slots'] = ['tabs' => $tabs];
        $node->f['fallback'] = $fallback;
        $attrs = Extensions::remainingAttrs($claim->engineNode);
        if ($attrs !== null) {
            $node->f['attrs'] = $attrs;
        }

        return $node;
    }

    /**
     * @param \MarkupCarve\Carve\Node $div
     * @param array<string, string> $source
     *
     * @return \MarkupCarve\Carve\Node
     */
    private static function tab(Node $div, array $source): Node
    {
        $title = PlainText::nodes($div->f['title'] ?? []);
        $body = $div->children ?? [];
        $fallback = [];
        if ($title !== []) {
            $strong = new Node('strong', array_map(Extensions::copy(...), $title));
            $fallback[] = new Node('paragraph', [$strong]);
        }
        foreach ($body as $block) {
            $fallback[] = Extensions::copy($block);
        }
        $node = Node::at('block_extension', $div->start, $div->end);
        $node->children = [];
        $node->f['name'] = 'carve.tab';
        $node->f['version'] = '1';
        $node->f['slots'] = $title === [] ? ['body' => $body] : ['title' => $title, 'body' => $body];
        $node->f['fallback'] = $fallback;
        $node->f['source'] = $source;
        $attrs = Extensions::remainingAttrs($div);
        if ($attrs !== null) {
            $node->f['attrs'] = $attrs;
        }

        return $node;
    }
}

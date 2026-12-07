<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Node as TypedNode;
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
            renderer: $renderer ? new ClosureRenderer($mode === 'aria' ? self::renderAria(...) : self::render(...)) : null,
            buildTimeRenderer: $renderer ? new ClosureRenderer(self::renderStatic(...)) : null,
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

    /**
     * C2-X-043 to C2-X-048: one radio input, one linked label and one panel per tab; every panel stays in the HTML.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     *
     * @return string
     */
    public static function render(TypedNode $node, RenderHost $host): string
    {
        $controls = '';
        $panels = '';
        $tabs = self::tabsOf($node);
        $selected = self::selected($tabs);
        $group = self::group($tabs, $host, false);
        foreach ($tabs as $at => $tab) {
            $title = self::slot($tab, 'title');
            $label = $title === [] ? 'Tab ' . ($at + 1) : ($host->plainText)($title);
            $id = $group . '-' . $at;
            $writtenId = $host->attribute('id', $id);
            $controls .= '<input type="radio" name="' . $host->attribute('id', $group) . '" id="'
                . $writtenId . '"' . ($at === $selected ? ' checked' : '') . '>';
            $shownTitle = $title === [] ? RenderHost::escapeText($label) : ($host->inlines)($title);
            $controls .= '<label for="' . $writtenId . '">' . $shownTitle
                . '</label>';
            $panels .= '<div class="tab-panel" role="group" aria-label="' . RenderHost::escapeAttribute($label) . '">'
                . ($host->blocks)(self::slot($tab, 'body')) . '</div>';
        }

        return self::wrapper($node, $host, 'group')
            . $controls . $panels . '</div>';
    }

    /**
     * C2-X-043: WAI-ARIA tablist controls and named panels, with no script.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function renderAria(TypedNode $node, RenderHost $host): string
    {
        $tabs = self::tabsOf($node);
        $selected = self::selected($tabs);
        $group = self::group($tabs, $host, true);
        $controls = '';
        $panels = '';
        foreach ($tabs as $at => $tab) {
            $title = self::slot($tab, 'title');
            $label = $title === [] ? 'Tab ' . ($at + 1) : ($host->plainText)($title);
            $id = $group . '-' . $at;
            $panel = $id . '-panel';
            $active = $at === $selected;
            $writtenId = $host->attribute('id', $id);
            $writtenPanel = $host->attribute('id', $panel);
            $controls .= '<button type="button" role="tab" id="' . $writtenId . '" aria-selected="' . ($active ? 'true' : 'false')
                . '" aria-controls="' . $writtenPanel . '"' . ($active ? '' : ' tabindex="-1"') . '>'
                . ($title === [] ? RenderHost::escapeText($label) : ($host->inlines)($title)) . '</button>';
            $panels .= '<div class="tab-panel" role="tabpanel" id="' . $writtenPanel . '" aria-labelledby="' . $writtenId . '"'
                . ($active ? '' : ' hidden') . '>' . ($host->blocks)(self::slot($tab, 'body')) . '</div>';
        }

        return self::wrapper($node, $host, 'tablist') . $controls . $panels . '</div>';
    }

    private static function wrapper(TypedNode $node, RenderHost $host, string $role): string
    {
        if (!$node instanceof BlockExtension) {
            return '<div>';
        }
        $attrs = $node->attrs;
        $pairs = [];
        if (AuthorAttrs::value($attrs, 'role') === null) {
            $pairs[] = ['role', $role];
        }
        if (AuthorAttrs::value($attrs, 'aria-label') === null && AuthorAttrs::value($attrs, 'aria-labelledby') === null) {
            $pairs[] = ['aria-label', $host->groupLabel];
        }
        $decorated = NodeAttributes::with($attrs, ['tabs'], $pairs, true);

        return '<div' . $host->attributes($node->withAttrs($decorated)) . '>';
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Generated\BlockExtension> $tabs
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     * @param bool $aria
     */
    private static function group(array $tabs, RenderHost $host, bool $aria): string
    {
        do {
            $group = ($host->nextId)('tabs', false);
            $conflict = false;
            foreach ($tabs as $at => $_tab) {
                if (($host->idTaken)($group . '-' . $at) || ($aria && ($host->idTaken)($group . '-' . $at . '-panel'))) {
                    $conflict = true;

                    break;
                }
            }
        } while ($conflict);

        return $group;
    }

    /**
     * C2-X-043: the build-time channel has content sections and no controls.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function renderStatic(TypedNode $node, RenderHost $host): string
    {
        $sections = '';
        foreach (self::tabsOf($node) as $at => $tab) {
            $title = self::slot($tab, 'title');
            $label = $title === [] ? RenderHost::escapeText('Tab ' . ($at + 1)) : ($host->inlines)($title);
            $sections .= '<section class="tabs-panel"><h3 class="tabs-label">' . $label . '</h3>'
                . ($host->blocks)(self::slot($tab, 'body')) . '</section>';
        }

        return self::wrapper($node, $host, 'group')
            . $sections . '</div>';
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\Generated\BlockExtension>
     */
    private static function tabsOf(TypedNode $node): array
    {
        if (!$node instanceof BlockExtension) {
            return [];
        }
        $tabs = array_filter(self::slot($node, 'tabs'), static fn (TypedNode $tab): bool => $tab instanceof BlockExtension);

        return array_values($tabs);
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private static function slot(BlockExtension $node, string $name): array
    {
        return $node->slots?->items[$name] ?? [];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Generated\BlockExtension> $tabs
     */
    private static function selected(array $tabs): int
    {
        foreach ($tabs as $at => $tab) {
            if (AuthorAttrs::value($tab->attrs, 'selected') !== null) {
                return $at;
            }
        }

        return 0;
    }
}

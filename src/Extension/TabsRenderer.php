<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Node as TypedNode;

/**
 * The renderer of `carve.tabs` (C2-X-043 to C2-X-048) in one of its views.
 *
 * @internal
 */
final readonly class TabsRenderer implements NodeRenderer
{
    public function __construct(private TabsView $view)
    {
    }

    public function render(TypedNode $node, RenderHost $host): string
    {
        return match ($this->view) {
            TabsView::Css => $this->css($node, $host),
            TabsView::Aria => $this->aria($node, $host),
            TabsView::Static => $this->sections($node, $host),
        };
    }

    /**
     * C2-X-043 to C2-X-048: one radio input, one linked label and one panel per tab; every panel stays in the HTML.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     *
     * @return string
     */
    private function css(TypedNode $node, RenderHost $host): string
    {
        $controls = '';
        $panels = '';
        $tabs = $this->tabsOf($node);
        $selected = $this->selected($tabs);
        $group = $this->group($tabs, $host, false);
        foreach ($tabs as $at => $tab) {
            $title = $this->slot($tab, 'title');
            $label = $title === [] ? 'Tab ' . ($at + 1) : ($host->plainText)($title);
            $id = $group . '-' . $at;
            $writtenId = $host->attribute('id', $id);
            $controls .= '<input type="radio" name="' . $host->attribute('id', $group) . '" id="'
                . $writtenId . '"' . ($at === $selected ? ' checked' : '') . '>';
            $shownTitle = $title === [] ? RenderHost::escapeText($label) : ($host->inlines)($title);
            $controls .= '<label for="' . $writtenId . '">' . $shownTitle
                . '</label>';
            $panels .= '<div class="tab-panel" role="group" aria-label="' . RenderHost::escapeAttribute($label) . '">'
                . ($host->blocks)($this->slot($tab, 'body')) . '</div>';
        }

        return $this->wrapper($node, $host, 'group')
            . $controls . $panels . '</div>';
    }

    /**
     * C2-X-043: WAI-ARIA tablist controls and named panels, with no script.
     */
    private function aria(TypedNode $node, RenderHost $host): string
    {
        $tabs = $this->tabsOf($node);
        $selected = $this->selected($tabs);
        $group = $this->group($tabs, $host, true);
        $controls = '';
        $panels = '';
        foreach ($tabs as $at => $tab) {
            $title = $this->slot($tab, 'title');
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
                . ($active ? '' : ' hidden') . '>' . ($host->blocks)($this->slot($tab, 'body')) . '</div>';
        }

        return $this->wrapper($node, $host, 'tablist') . $controls . $panels . '</div>';
    }

    private function wrapper(TypedNode $node, RenderHost $host, string $role): string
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
    private function group(array $tabs, RenderHost $host, bool $aria): string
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
     */
    private function sections(TypedNode $node, RenderHost $host): string
    {
        $sections = '';
        foreach ($this->tabsOf($node) as $at => $tab) {
            $title = $this->slot($tab, 'title');
            $label = $title === [] ? RenderHost::escapeText('Tab ' . ($at + 1)) : ($host->inlines)($title);
            $sections .= '<section class="tabs-panel"><h3 class="tabs-label">' . $label . '</h3>'
                . ($host->blocks)($this->slot($tab, 'body')) . '</section>';
        }

        return $this->wrapper($node, $host, 'group')
            . $sections . '</div>';
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\Generated\BlockExtension>
     */
    private function tabsOf(TypedNode $node): array
    {
        if (!$node instanceof BlockExtension) {
            return [];
        }
        $tabs = array_filter($this->slot($node, 'tabs'), static fn (TypedNode $tab): bool => $tab instanceof BlockExtension);

        return array_values($tabs);
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function slot(BlockExtension $node, string $name): array
    {
        return $node->slots?->items[$name] ?? [];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Generated\BlockExtension> $tabs
     */
    private function selected(array $tabs): int
    {
        foreach ($tabs as $at => $tab) {
            if (AuthorAttrs::value($tab->attrs, 'selected') !== null) {
                return $at;
            }
        }

        return 0;
    }
}

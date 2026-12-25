<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;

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

    public function render(TypedNode $node, RenderHost $host): OutputNode
    {
        return match ($this->view) {
            TabsView::Css => $this->css($node, $host),
            TabsView::Aria => $this->aria($node, $host),
            TabsView::Static => $this->sections($node, $host),
        };
    }

    /**
     * C2-X-043 to C2-X-048: one radio input, one linked label and one panel per tab; every panel stays in the HTML.
     */
    private function css(TypedNode $node, RenderHost $host): OutputNode
    {
        $controls = [];
        $panels = [];
        $tabs = $this->tabsOf($node);
        $selected = $this->selected($tabs);
        $group = $host->nextId('tabs', array_map(static fn (int $at): string => '-' . $at, array_keys($tabs)));
        foreach ($tabs as $at => $tab) {
            $title = $this->slot($tab, 'title');
            $label = $title === [] ? 'Tab ' . ($at + 1) : $host->plainText($title);
            $id = $group . '-' . $at;
            $language = $this->language($tab, $host);
            $input = [new Attribute('type', 'radio'), new Attribute('name', $group), new Attribute('id', $id)];
            if ($at === $selected) {
                $input[] = new Attribute('checked', true);
            }
            $controls[] = new Element('input', $input);
            $text = $title === [] ? new Text($label) : $host->inlines((new ContentKinds($title))->inlines());
            $controls[] = new Element('label', [new Attribute('for', $id), ...$language], [$text]);
            $panels[] = new Element(
                'div',
                [new Attribute('class', 'tab-panel'), ...$language, new Attribute('role', 'group'), new Attribute('aria-label', $label)],
                [$host->blocks((new ContentKinds($this->slot($tab, 'body')))->blocks())],
            );
        }

        return $this->wrapper($node, $host, 'group', [...$controls, ...$panels]);
    }

    /**
     * C2-X-043: WAI-ARIA tablist controls and named panels, with no script.
     */
    private function aria(TypedNode $node, RenderHost $host): OutputNode
    {
        $tabs = $this->tabsOf($node);
        $selected = $this->selected($tabs);
        $suffixes = [];
        foreach (array_keys($tabs) as $at) {
            array_push($suffixes, '-' . $at, '-' . $at . '-panel');
        }
        $group = $host->nextId('tabs', $suffixes);
        $controls = [];
        $panels = [];
        foreach ($tabs as $at => $tab) {
            $title = $this->slot($tab, 'title');
            $label = $title === [] ? 'Tab ' . ($at + 1) : $host->plainText($title);
            $id = $group . '-' . $at;
            $language = $this->language($tab, $host);
            $panel = $id . '-panel';
            $active = $at === $selected;
            $button = [
                new Attribute('type', 'button'),
                new Attribute('role', 'tab'),
                new Attribute('id', $id),
                new Attribute('aria-selected', $active ? 'true' : 'false'),
                new Attribute('aria-controls', $panel),
                ...$language,
            ];
            if (!$active) {
                $button[] = new Attribute('tabindex', '-1');
            }
            $text = $title === [] ? new Text($label) : $host->inlines((new ContentKinds($title))->inlines());
            $controls[] = new Element('button', $button, [$text]);
            $panelAttributes = [
                new Attribute('class', 'tab-panel'),
                new Attribute('role', 'tabpanel'),
                new Attribute('id', $panel),
                new Attribute('aria-labelledby', $id),
                ...$language,
            ];
            if (!$active) {
                $panelAttributes[] = new Attribute('hidden', true);
            }
            $panels[] = new Element('div', $panelAttributes, [$host->blocks((new ContentKinds($this->slot($tab, 'body')))->blocks())]);
        }

        return $this->wrapper($node, $host, 'tablist', [...$controls, ...$panels]);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     * @param string $role
     * @param array<\MarkupCarve\Carve\Extension\Output\OutputNode> $children
     */
    private function wrapper(TypedNode $node, RenderHost $host, string $role, array $children): Element
    {
        if (!$node instanceof BlockExtension) {
            return new Element('div', [], $children);
        }
        $attrs = $node->attrs;
        $pairs = [];
        if (AuthorAttrs::value($attrs, 'role') === null) {
            $pairs[] = ['role', $role];
        }
        if (AuthorAttrs::value($attrs, 'aria-label') === null && AuthorAttrs::value($attrs, 'aria-labelledby') === null) {
            $pairs[] = ['aria-label', $host->labels->tabsGroup ?? ''];
        }
        $decorated = NodeAttributes::with($attrs, ['tabs'], $pairs, true);

        return new Element('div', $host->attributes($node->withAttrs($decorated), AttributeMode::Block), $children);
    }

    /**
     * C2-X-043: the build-time channel has content sections and no controls.
     */
    private function sections(TypedNode $node, RenderHost $host): OutputNode
    {
        $sections = [];
        foreach ($this->tabsOf($node) as $at => $tab) {
            $title = $this->slot($tab, 'title');
            $label = $title === [] ? new Text('Tab ' . ($at + 1)) : $host->inlines((new ContentKinds($title))->inlines());
            $sections[] = new Element('section', [new Attribute('class', 'tabs-panel'), ...$this->language($tab, $host)], [
                new Element('h3', [new Attribute('class', 'tabs-label')], [$label]),
                $host->blocks((new ContentKinds($this->slot($tab, 'body')))->blocks()),
            ]);
        }

        return $this->wrapper($node, $host, 'group', $sections);
    }

    /**
     * The `lang` and `dir` of a tab, which its label and its panel both take.
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    private function language(BlockExtension $tab, RenderHost $host): array
    {
        return $host->attributes($tab->withAttrs(null));
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\Node\BlockExtension>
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
     * @param array<\MarkupCarve\Carve\Ast\Node\BlockExtension> $tabs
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

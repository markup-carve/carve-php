<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Value\Attributes;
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
            $own = $this->panel($tab, $host, 'tab-panel');
            $input = [new Attribute('type', 'radio'), new Attribute('name', $group), new Attribute('id', $id)];
            if ($at === $selected) {
                $input[] = new Attribute('checked', true);
            }
            $controls[] = new Element('input', $input);
            $text = $title === [] ? new Text($label) : $host->inlines((new ContentKinds($title))->inlines());
            $controls[] = new Element('label', [new Attribute('for', $id), ...$this->language($own)], [$text]);
            $panels[] = new Element(
                'div',
                [
                    ...$own,
                    ...array_values($this->generated($tab, 'group', 'aria-label', $label)),
                ],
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
            $active = $at === $selected;
            [$panel, $panelAttributes] = $this->ariaPanel($tab, $host, $id, !$active);
            $button = [
                new Attribute('type', 'button'),
                new Attribute('role', 'tab'),
                new Attribute('id', $id),
                new Attribute('aria-selected', $active ? 'true' : 'false'),
                new Attribute('aria-controls', $panel),
                ...$this->language($panelAttributes),
            ];
            if (!$active) {
                $button[] = new Attribute('tabindex', '-1');
            }
            $text = $title === [] ? new Text($label) : $host->inlines((new ContentKinds($title))->inlines());
            $controls[] = new Element('button', $button, [$text]);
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
        $pairs = $this->unauthored($node->attrs, $role, 'aria-label', $host->labels->tabsGroup ?? '');
        $decorated = NodeAttributes::with($node->attrs, ['tabs'], $pairs, true);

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
            $sections[] = new Element('section', $this->panel($tab, $host, 'tabs-panel'), [
                new Element('h3', [new Attribute('class', 'tabs-label')], [$label]),
                $host->blocks((new ContentKinds($this->slot($tab, 'body')))->blocks()),
            ]);
        }

        return $this->wrapper($node, $host, 'group', $sections);
    }

    /**
     * C2-X-047: the generated role and name that no authored attribute replaces.
     *
     * @return array<array{string, string}>
     */
    private function unauthored(?Attributes $attrs, string $role, string $key, string $name): array
    {
        $pairs = AuthorAttrs::value($attrs, 'role') === null ? [['role', $role]] : [];
        if (AuthorAttrs::value($attrs, 'aria-label') === null && AuthorAttrs::value($attrs, 'aria-labelledby') === null) {
            $pairs[] = [$key, $name];
        }

        return $pairs;
    }

    /**
     * The authored attributes of a tab without `selected`, which only chooses the tab (C2-X-056).
     */
    private function panelKeys(BlockExtension $tab): ?Attributes
    {
        return AuthorAttrs::without($tab->attrs, ['selected']);
    }

    /**
     * The generated role and name of a panel, which no filter for authored values reads.
     *
     * @return array<string, \MarkupCarve\Carve\Extension\Output\Attribute>
     */
    private function generated(BlockExtension $tab, string $role, string $key, string $name): array
    {
        $attributes = [];
        foreach ($this->unauthored($tab->attrs, $role, $key, $name) as [$attribute, $value]) {
            $attributes[$attribute] = new Attribute($attribute, $value);
        }

        return $attributes;
    }

    /**
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    private function panel(BlockExtension $tab, RenderHost $host, string $class): array
    {
        return $host->attributes($tab->withAttrs(NodeAttributes::with($this->panelKeys($tab), [$class], drop: true)));
    }

    /**
     * The ARIA panel: the generated attributes keep their order, and an authored id that `aria-controls` can name takes
     * the place of the generated one.
     *
     * @return array{string, array<\MarkupCarve\Carve\Extension\Output\Attribute>}
     */
    private function ariaPanel(BlockExtension $tab, RenderHost $host, string $button, bool $hidden): array
    {
        $id = $button . '-panel';
        $class = [];
        $rest = [];
        foreach ($this->panel($tab, $host, 'tab-panel') as $attribute) {
            if ($attribute->name === 'id') {
                $own = (string)$attribute->value;
                $id = $own !== '' && strcspn($own, "\t\n\f\r ") === strlen($own) ? $own : $id;
            } elseif ($attribute->name === 'class') {
                $class[] = $attribute;
            } else {
                $rest[] = $attribute;
                $hidden = $hidden && strtolower($attribute->name) !== 'hidden';
            }
        }
        $generated = $this->generated($tab, 'tabpanel', 'aria-labelledby', $button);
        $role = array_intersect_key($generated, ['role' => true]);
        $name = array_diff_key($generated, $role);
        if ($hidden) {
            $rest[] = new Attribute('hidden', true);
        }

        return [$id, [...$class, ...array_values($role), new Attribute('id', $id), ...array_values($name), ...$rest]];
    }

    /**
     * C2-X-044: the language and the direction of a panel, for its label or button.
     *
     * @param array<\MarkupCarve\Carve\Extension\Output\Attribute> $panel
     *
     * @return list<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    private function language(array $panel): array
    {
        return array_values(array_filter(
            $panel,
            static fn (Attribute $attribute): bool => in_array(strtolower($attribute->name), ['lang', 'dir'], true),
        ));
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

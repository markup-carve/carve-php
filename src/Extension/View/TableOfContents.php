<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\Toc;
use MarkupCarve\Carve\Extension\ViewTransform;

/**
 * `Navigation::tableOfContents()`: a `carve.toc` of the headings a section wraps, at the top or bottom of the view.
 *
 * @internal
 */
final readonly class TableOfContents implements ViewTransform
{
    private ViewEdit $edit;

    /**
     * @param int $minLevel
     * @param int $maxLevel
     * @param bool $ordered
     * @param string $cssClass
     * @param bool $bottom
     * @param array<string, bool|string> $props
     */
    public function __construct(
        private int $minLevel,
        private int $maxLevel,
        private bool $ordered,
        private string $cssClass,
        private bool $bottom,
        private array $props,
    ) {
        $this->edit = new ViewEdit();
    }

    public function transform(Document $view): Document
    {
        $list = $this->entryList($view);
        if ($list === null) {
            return $view;
        }
        $toc = new BlockExtension(
            [],
            Toc::TOC,
            $this->edit->copies([$list]),
            '1',
            props: $this->props === [] ? null : new JsonValue(json_encode($this->props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
            slots: new NodeSlots(['list' => [$list]]),
            attrs: $this->edit->attributes(null, [$this->cssClass]),
        );
        $view = $this->edit->declared($view, Toc::TOC, ['list']);

        return $view->withChildren($this->bottom ? [...$view->children, $toc] : [$toc, ...$view->children]);
    }

    /**
     * A deeper entry nests under the entry before it; a shallower one closes the lists deeper than it.
     */
    private function entryList(Document $view): ?ListNode
    {
        $titles = new HeadingTitles(Toc::TOC);
        $root = new TocBranch();
        $levels = [];
        $branches = [$root];
        foreach ($view->children as $node) {
            if (!$node instanceof Heading || $node->level < $this->minLevel || $node->level > $this->maxLevel) {
                continue;
            }
            $id = $this->edit->headingId($node);
            if ($id === null) {
                continue;
            }
            $level = $node->level;
            $levels = $levels === [] ? [$level] : $levels;
            $top = count($branches) - 1;
            if (!$branches[$top]->isEmpty() && $level > $levels[$top]) {
                $branches[] = $branches[$top]->open();
                $levels[] = $level;
                $top++;
            } elseif (!$branches[$top]->isEmpty()) {
                while ($top > 0 && $level <= $levels[$top - 1]) {
                    array_pop($levels);
                    array_pop($branches);
                    $top--;
                }
                $levels[$top] = $level;
            }
            $branches[$top]->add($this->edit->link('#' . $id, $titles->derivedInlines($node->children)));
        }

        return $root->isEmpty() ? null : $root->node($this->ordered);
    }
}

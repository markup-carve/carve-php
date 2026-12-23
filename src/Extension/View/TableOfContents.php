<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListNode;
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
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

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
            (new CoreFallback())->of([$list], BlockContent::class),
            '1',
            props: $this->props === [] ? null : new JsonValue(json_encode($this->props, self::JSON)),
            slots: new NodeSlots(['list' => [$list]]),
            attrs: $this->edit->attributes(null, [$this->cssClass]),
        );
        $view = $this->edit->declared($view, Toc::TOC, ['list']);

        return $view->withChildren($this->bottom ? [...$view->children, $toc] : [$toc, ...$view->children]);
    }

    private function entryList(Document $view): ?ListNode
    {
        $titles = new HeadingTitles(Toc::TOC);
        $entries = [];
        foreach ($view->children as $node) {
            if (!$node instanceof Heading || $node->level < $this->minLevel || $node->level > $this->maxLevel) {
                continue;
            }
            $id = $this->edit->headingId($node);
            if ($id !== null) {
                $entries[] = new TocEntry($node->level, $id, $titles->derivedInlines($node->children));
            }
        }

        return (new TocList())->of($entries, $this->ordered);
    }
}

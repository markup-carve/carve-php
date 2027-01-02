<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\Toc;
use MarkupCarve\Carve\Json\TreeNumbers;

/**
 * `Navigation::tableOfContents()`: a `carve.toc` of the headings a section wraps, at the top or bottom of the view.
 *
 * @internal
 */
final readonly class TableOfContents implements BuildsFallbacks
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
     * @param \MarkupCarve\Carve\Extension\View\CoreFallback $fallback
     */
    public function __construct(
        private int $minLevel,
        private int $maxLevel,
        private bool $ordered,
        private string $cssClass,
        private bool $bottom,
        private array $props,
        private CoreFallback $fallback = new CoreFallback(),
    ) {
        $this->edit = new ViewEdit();
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self($this->minLevel, $this->maxLevel, $this->ordered, $this->cssClass, $this->bottom, $this->props, $fallback);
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
            $this->fallback->of([$list], BlockContent::class),
            '1',
            props: $this->props === [] ? null : new JsonValue((new TreeNumbers())->text($this->props, self::JSON)),
            slots: new NodeSlots(['list' => [$list]]),
            attrs: $this->edit->attributes(null, [$this->cssClass]),
        );
        $view = $this->edit->declared($view, Toc::TOC, ['list']);

        return $view->withChildren($this->bottom ? [...$view->children, $toc] : [$toc, ...$view->children]);
    }

    private function entryList(Document $view): ?ListNode
    {
        return (new TocList())->of($this->entries($view->children, new HeadingTitles(Toc::TOC)), $this->ordered);
    }

    /**
     * The entries of the headings among the blocks, those of an expanded include in its place (C2-X-077, C2-N-075).
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     * @param \MarkupCarve\Carve\Extension\View\HeadingTitles $titles
     *
     * @return list<\MarkupCarve\Carve\Extension\View\TocEntry>
     */
    private function entries(array $blocks, HeadingTitles $titles): array
    {
        $entries = [];
        foreach ($blocks as $node) {
            if ($node instanceof IncludeNode) {
                array_push($entries, ...$this->entries($node->children ?? [], $titles));

                continue;
            }
            if (!$node instanceof Heading || $node->level < $this->minLevel || $node->level > $this->maxLevel) {
                continue;
            }
            $id = $this->edit->headingId($node);
            if ($id !== null) {
                $entries[] = new TocEntry($node->level, $id, $titles->derivedInlines($node->children));
            }
        }

        return $entries;
    }
}

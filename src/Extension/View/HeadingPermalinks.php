<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Span;
use function in_array;

/**
 * `Navigation::headingPermalinks()`: a link to its own id on each heading that has one.
 *
 * @internal
 */
final readonly class HeadingPermalinks implements ScopedViewTransform, BuildsFallbacks
{
    private ViewEdit $edit;

    /**
     * @param string $owner
     * @param string $symbol
     * @param string $cssClass
     * @param string $ariaLabel
     * @param array<int> $levels
     * @param bool $prepend
     * @param bool $showOnHover
     * @param bool $copyToClipboard
     * @param \MarkupCarve\Carve\Extension\View\CoreFallback $fallback
     */
    public function __construct(
        private string $owner,
        private string $symbol,
        private string $cssClass,
        private string $ariaLabel,
        private array $levels,
        private bool $prepend,
        private bool $showOnHover,
        private bool $copyToClipboard,
        private CoreFallback $fallback = new CoreFallback(),
    ) {
        $this->edit = new ViewEdit();
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self(
            $this->owner,
            $this->symbol,
            $this->cssClass,
            $this->ariaLabel,
            $this->levels,
            $this->prepend,
            $this->showOnHover,
            $this->copyToClipboard,
            $fallback,
        );
    }

    public function transform(Document $view): Document
    {
        return $this->transformIn($view, null, new ViewTypography());
    }

    public function transformIn(Document $view, ?IncludeScope $scope, ViewTypography $typography): Document
    {
        $titles = new HeadingTitles($this->owner, $scope, $typography, $this->fallback);
        $view = $titles->freezeReferences($this->edit->declared($view, $this->owner));
        $titles->read($view);
        $view = ViewRewrite::document($view, function (Node $node): ?array {
            if (!$node instanceof Heading || !in_array($node->level, $this->levels, true)) {
                return null;
            }
            $id = $this->edit->headingId($node);
            if ($id === null) {
                return null;
            }
            $heading = $this->edit->pinned($node);
            $link = $this->anchor('#' . $id);
            $space = $this->edit->chrome($this->edit->text(' '), $this->owner);
            $children = $this->prepend ? [$link, $space, ...$heading->children] : [...$heading->children, $space, $link];

            return [$heading->withChildren($children)];
        }, true);

        return $titles->freezeCrossReferences($view);
    }

    private function anchor(string $href): Link|Span
    {
        $pairs = [['aria-label', $this->ariaLabel]];
        if ($this->copyToClipboard) {
            $pairs[] = ['data-permalink-copy', ''];
        }
        $anchor = $this->edit->link($href, [$this->edit->text($this->symbol)], $this->edit->attributes(null, [$this->cssClass], $pairs));
        if (!$this->showOnHover) {
            return $this->edit->chrome($anchor, $this->owner);
        }

        $wrapper = new Span([$anchor], $this->edit->attributes(null, ['permalink-wrapper', 'permalink-hover']));

        return $this->edit->chrome($wrapper, $this->owner);
    }
}

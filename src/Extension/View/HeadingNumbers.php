<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Xref;

/**
 * `Navigation::headingNumbers()`: section numbers before the headings a section wraps, and cross-references written
 * with the number.
 *
 * @internal
 */
final readonly class HeadingNumbers implements ScopedViewTransform, BuildsFallbacks
{
    private ViewEdit $edit;

    public function __construct(
        private string $owner,
        private int $minLevel,
        private string $label,
        private CrossReferenceForm $crossref,
        private bool $titled,
        private CoreFallback $fallback = new CoreFallback(),
    ) {
        $this->edit = new ViewEdit();
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self($this->owner, $this->minLevel, $this->label, $this->crossref, $this->titled, $fallback);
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
        $numbering = new SectionNumbering($this->minLevel, $titles, $this->titled);
        $view = $view->withChildren($this->blocks($view->children, $numbering));
        $byId = $numbering->targets();
        if ($this->crossref === CrossReferenceForm::Title || $byId === []) {
            return $titles->freezeCrossReferences($view);
        }

        return $titles->freezeCrossReferences($view, function (Xref $xref, string $key) use ($byId, $titles): ?Link {
            $target = $byId[$key] ?? null;
            if ($target === null) {
                return null;
            }
            $children = $this->crossref === CrossReferenceForm::Number
                ? [$this->edit->text($this->label . ' ' . $target->number)]
                : [$this->edit->text($this->label . ' ' . $target->number . ' - '), ...$titles->title('n:' . $key, $target->title)];

            return $titles->crossReferenceLink($xref, $children);
        });
    }

    /**
     * The blocks with their headings numbered, those of an expanded include in its place (C2-X-077, C2-N-075).
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     * @param \MarkupCarve\Carve\Extension\View\SectionNumbering $numbering
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function blocks(array $blocks, SectionNumbering $numbering): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $out[] = match (true) {
                $block instanceof Heading => $this->numbered($block, $numbering),
                $block instanceof IncludeNode && $block->children !== null
                    => $block->withChildren($this->blocks($block->children, $numbering)),
                default => $block,
            };
        }

        return $out;
    }

    private function numbered(Heading $heading, SectionNumbering $numbering): Heading
    {
        $number = $numbering->next($heading);
        if ($number === null) {
            return $heading;
        }
        $span = new Span([$this->edit->text($number)], $this->edit->attributes(null, ['section-number']));
        $span = $this->edit->chrome($span, $this->owner);
        $space = $this->edit->chrome($this->edit->text(' '), $this->owner);
        $pinned = $this->edit->pinned($heading);

        return $pinned->withChildren([$span, $space, ...$pinned->children]);
    }
}

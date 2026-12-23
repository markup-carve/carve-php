<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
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
        $blocks = [];
        foreach ($view->children as $block) {
            $blocks[] = $block instanceof Heading ? $this->numbered($block, $numbering) : $block;
        }
        $view = $view->withChildren($blocks);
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

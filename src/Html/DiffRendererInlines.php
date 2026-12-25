<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup as TypedDiffMarkup;
use MarkupCarve\Carve\Html\Typed\Diff\DiffStepKind;
use MarkupCarve\Carve\Html\Typed\Diff\InlineHtml;
use MarkupCarve\Carve\Html\Typed\Diff\LinkNoteMarks;
use MarkupCarve\Carve\Option\RenderProfile;

/**
 * The inline nodes of `DiffRenderer`, with the text of a changed link.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 *
 * @internal
 */
trait DiffRendererInlines
{
    /**
     * @phpstan-param DiffNode $node
     *
     * @param array<string, array|bool|int|string|null> $node
     * @param bool $deleted
     * @param bool $oldLive
     */
    private function inlineHtml(array $node, bool $deleted = false, bool $oldLive = false): InlineHtml
    {
        if ($node['type'] === NodeType::SoftBreak->value) {
            return new InlineHtml("\n");
        }
        $profile = $this->options['profile'] ?? RenderProfile::Full->value;
        if ($node['type'] === NodeType::Text->value && $profile === RenderProfile::Full->value) {
            return new InlineHtml(Escape::text($node['value'] ?? ''));
        }
        $inline = $this->linkNotes === null ? $node : ['type' => 'link', 'href' => LinkNoteMarks::HREF, 'children' => [$node]];
        $html = $this->markup->paragraphText($this->fragment(['type' => 'paragraph', 'children' => [$inline]], $deleted, $oldLive));

        return $this->linkNotes?->split($html) ?? new InlineHtml($html);
    }

    /**
     * @phpstan-param DiffNode $node
     *
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffStepKind $kind
     * @param array<string, array|bool|int|string|null> $node
     */
    private function markedInline(DiffStepKind $kind, array $node): string
    {
        $inline = $this->inlineHtml($node, $kind === DiffStepKind::Old);
        $this->linkNotes?->add($kind, $inline->notes);

        return $this->markup->mark($kind === DiffStepKind::Old ? 'old' : 'new', $inline->html);
    }

    /**
     * C2-H-081, C2-H-088: link text holds no anchor, neither that of a link nor that of a note.
     *
     * @phpstan-param DiffNode $a
     * @phpstan-param DiffNode $b
     *
     * @param array<string, array|bool|int|string|null> $a
     * @param array<string, array|bool|int|string|null> $b
     */
    private function pairedLink(array $a, array $b): string
    {
        $old = $a['children'] ?? [];
        $next = $b['children'] ?? [];
        $outer = $this->linkNotes;
        $this->linkNotes = null;
        $html = $this->inlineFragment($b);
        $this->linkNotes = $outer;
        $anchor = str_starts_with($html, '<a ');
        if (!$anchor) {
            return $this->plainLink($a, $b, $outer === null ? $html : $this->inlineFragment($b));
        }
        if ($outer !== null) {
            return $this->inlineSteps($old, $next);
        }
        $notes = $this->linkNotes = new LinkNoteMarks(new TypedDiffMarkup());
        $text = $this->inlineSteps($old, $next);
        $this->linkNotes = null;

        return substr($html, 0, (int)strpos($html, '>') + 1) . $text . '</a>' . $notes->html();
    }

    /**
     * A link that writes no anchor: a refused one writes its text alone, an unresolved reference its source.
     *
     * @phpstan-param DiffNode $a
     * @phpstan-param DiffNode $b
     *
     * @param array<string, array|bool|int|string|null> $a
     * @param array<string, array|bool|int|string|null> $b
     * @param string $html
     */
    private function plainLink(array $a, array $b, string $html): string
    {
        $next = $b['children'] ?? [];
        $text = '';
        foreach ($next as $child) {
            $text .= $this->inlineFragment($child);
        }

        return $html === $text ? $this->inlineSteps($a['children'] ?? [], $next)
            : $this->markedInline(DiffStepKind::Old, $a) . $this->markedInline(DiffStepKind::New, $b);
    }

    /**
     * @phpstan-param DiffNode $old
     * @phpstan-param DiffNode $next
     *
     * @param array<string, array|bool|int|string|null> $old
     * @param array<string, array|bool|int|string|null> $next
     */
    private function sameInline(array $old, array $next): string
    {
        $after = $this->inlineHtml($next);
        $live = $this->inlineHtml($old, false, true);
        $sameHtml = $this->markup->inert($live->html) === $this->markup->inert($after->html);
        $sameNotes = $this->markup->inert($live->notes) === $this->markup->inert($after->notes);
        if ($sameNotes) {
            $this->linkNotes?->add(DiffStepKind::Same, $after->notes);
        }
        if ($sameHtml && $sameNotes) {
            return $after->html;
        }
        $before = $this->inlineHtml($old, true);
        if (!$sameNotes) {
            $this->linkNotes?->add(DiffStepKind::Old, $before->notes);
            $this->linkNotes?->add(DiffStepKind::New, $after->notes);
        }

        return $sameHtml ? $after->html : $this->markup->mark('old', $before->html) . $this->markup->mark('new', $after->html);
    }
}

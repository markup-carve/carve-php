<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup as TypedDiffMarkup;
use MarkupCarve\Carve\Html\Typed\Diff\DiffStepKind;
use MarkupCarve\Carve\Html\Typed\Diff\InlineHtml;
use MarkupCarve\Carve\Html\Typed\Diff\LinkNoteMarks;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\SoftBreak;

/**
 * The inline nodes of `DiffRenderer`, with the text of a changed link.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Step from \MarkupCarve\Carve\Html\DiffRenderer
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
            return new InlineHtml($this->softBreak());
        }
        if ($node['type'] === NodeType::Text->value) {
            return new InlineHtml(Escape::text($node['value'] ?? ''));
        }
        $node = (new DiffInlineKeys())->without($node);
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
     * A soft break as the render writes it.
     */
    private function softBreak(): string
    {
        return match ($this->engineOptions->softBreak) {
            SoftBreak::Br => $this->engineOptions->xhtml ? "<br />\n" : "<br>\n",
            SoftBreak::Space => ' ',
            SoftBreak::Newline => "\n",
        };
    }

    /**
     * C2-H-221: aligns inline nodes. Under a profile adjacent texts read as one, so lists with the same text are the
     * same, and between two equal nodes the texts are joined before they pair.
     *
     * @param list<DiffNode> $a
     * @param list<DiffNode> $b
     *
     * @return list<Step>
     */
    private function alignInlines(array $a, array $b): array
    {
        $steps = self::align($a, $b);
        if (!$this->isProfiled() || $this->allSame($steps) || (!$this->hasJoints($a) && !$this->hasJoints($b))) {
            return $steps;
        }
        $joined = self::align($this->joinedTexts($a), $this->joinedTexts($b));
        if ($this->allSame($joined)) {
            return $joined;
        }
        $out = [];
        $gap = [];
        foreach ($steps as $step) {
            if ($step['kind'] !== 'same') {
                $gap[] = $step;

                continue;
            }
            array_push($out, ...$this->joinedGap($gap));
            $out[] = $step;
            $gap = [];
        }
        array_push($out, ...$this->joinedGap($gap));

        return $out;
    }

    /**
     * @param list<Step> $steps
     *
     * @return list<Step>
     */
    private function joinedGap(array $steps): array
    {
        $removed = array_column($steps, 'old');
        $added = array_column($steps, 'next');

        return $this->hasJoints($removed) || $this->hasJoints($added)
            ? self::align($this->joinedTexts($removed), $this->joinedTexts($added)) : $steps;
    }

    /**
     * @param list<Step> $steps
     */
    private function allSame(array $steps): bool
    {
        return array_unique(array_column($steps, 'kind')) === ['same'];
    }

    /**
     * @param list<DiffNode> $nodes
     */
    private function hasJoints(array $nodes): bool
    {
        foreach ($nodes as $at => $node) {
            if ($node['type'] === NodeType::Text->value && ($nodes[$at + 1]['type'] ?? null) === NodeType::Text->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<DiffNode> $nodes
     *
     * @return list<DiffNode>
     */
    private function joinedTexts(array $nodes): array
    {
        $out = [];
        $text = '';
        foreach ($nodes as $at => $node) {
            if ($node['type'] !== NodeType::Text->value) {
                $out[] = $node;

                continue;
            }
            $text .= $node['value'] ?? '';
            if (($nodes[$at + 1]['type'] ?? null) !== NodeType::Text->value) {
                $out[] = ['type' => $node['type'], 'value' => $text];
                $text = '';
            }
        }

        return $out;
    }

    private function isProfiled(): bool
    {
        return $this->engineOptions->profile !== RenderProfile::Full;
    }

    /**
     * The render of a paired node for its tags. A plain wrapper stands around a text there: its whole content again at
     * each level would cost the square of the nesting.
     *
     * @phpstan-param DiffNode $node
     *
     * @param array<string, array|bool|int|string|null> $node
     */
    private function shell(array $node): string
    {
        if (isset(DiffInlineKeys::WRAPPERS[$node['type']])) {
            $around = $node;
            $around['children'] = [['type' => NodeType::Text->value, 'value' => 'x']];
            $html = $this->inlineFragment($around);
            if (str_starts_with($html, $node['type'] === NodeType::Link->value ? '<a ' : '<')) {
                return $html;
            }
        }

        return $this->inlineFragment($node);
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
        $html = $this->shell($b);
        $this->linkNotes = $outer;
        if (!str_starts_with($html, '<a ')) {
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

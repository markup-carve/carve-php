<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;

/**
 * The section and heading ids, and the attributes `roundtrip` adds so HTML reads back as the same source
 * (C2-H-112, C2-H-138, C2-H-208).
 *
 * @internal
 */
final class TypedCarriers
{
    public function __construct(private Options $o, private AttrWriter $aw, private TypedHeadingIds $headingIds)
    {
    }

    /**
     * C2-H-027: a section takes the id of its heading, under `roundtrip` with the carrier of where the id came from.
     */
    public function section(Heading $heading): string
    {
        $id = $heading->attrs->id ?? $this->headingIds->generated($heading);
        if (!$this->o->roundtrip) {
            return match ($id) {
                null => '',
                '' => ' id="' . Escape::attr($this->o->idPrefix) . '"',
                default => ' id="' . Escape::attr($this->o->idPrefix === '' ? $id : $this->o->idPrefix . $id) . '"',
            };
        }

        // An authored empty id is written as `id=""` (C2-A-032); build() reads an explicit '' as no id.
        return $this->aw->build($this->idCarriers($heading), $id === '' ? null : $id ?? '', null)
            . ($id === '' ? ' id="' . Escape::attr($this->o->idPrefix) . '"' : '');
    }

    /**
     * The carriers of a heading element: its id's origin outside a section, then its source level under a shift.
     *
     * @return array<array{0: string, 1: string|null}>
     */
    public function heading(Heading $node, int $level, bool $inSection): array
    {
        return $this->withSourceLevel($inSection ? [] : $this->idCarriers($node), $level, []);
    }

    /**
     * The attributes of a heading above level 6, a `div` with the heading role.
     *
     * @return array<array{0: string, 1: string|null}>
     */
    public function deepHeading(Heading $node, int $level, bool $inSection): array
    {
        $element = [['role', 'heading'], ['aria-level', (string)$level]];

        return $this->withSourceLevel($inSection ? [] : $this->idCarriers($node), $level, $element);
    }

    /**
     * C2-H-030, C2-H-031: `type`, `start` and `data-delim` of an ordered list.
     *
     * @return array<array{0: string, 1: string}>
     */
    public function ordered(ListNodeMarkerOrdered $marker): array
    {
        $structural = [];
        $type = Tables::ORDERED_HTML_TYPE[$marker->style->value] ?? null;
        if ($type !== null) {
            $structural[] = ['type', $type];
        }
        $start = $marker->start ?? 1;
        if ($start !== 1) {
            $structural[] = ['start', (string)$start];
        }
        $delim = Tables::ORDERED_DATA_DELIM[$marker->delimiter->value] ?? null;
        if ($delim !== null) {
            $structural[] = ['data-delim', $delim];
        }

        return $structural;
    }

    /**
     * C2-H-112, C2-H-138: a bullet other than `-`, and whether the list is tight or loose.
     *
     * @return array<array{0: string, 1: string|null}>
     */
    public function list(ListNode $node, bool $tight, int $items): array
    {
        $out = [];
        if ($node->marker instanceof ListNodeMarkerBullet && $node->marker->char !== BulletChar::Hyphen) {
            $out[] = ['data-marker', $node->marker->char->value];
        }
        if ($tight) {
            $out[] = ['data-carve-tight', null];
        } elseif ($items > 1) {
            $out[] = ['data-carve-loose', null];
        }

        return $out;
    }

    /**
     * @return array<array{0: string, 1: string|null}>
     */
    private function idCarriers(Heading $heading): array
    {
        if (!$this->o->roundtrip) {
            return [];
        }
        if ($heading->attrs?->id !== null) {
            return [['data-carve-explicit-id', null]];
        }

        return $this->headingIds->generated($heading) !== null ? [['data-carve-generated-id', null]] : [];
    }

    /**
     * C2-H-208: under `roundtrip` a shifted heading carries its source level after the id carrier, before the role.
     *
     * @param array<array{0: string, 1: string|null}> $carriers
     * @param int $level
     * @param array<array{0: string, 1: string|null}> $element
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private function withSourceLevel(array $carriers, int $level, array $element): array
    {
        if (!$this->o->roundtrip || $this->o->headingShift === 0) {
            return [...$element, ...$carriers];
        }

        return [...$carriers, ['data-carve-source-level', (string)($level - $this->o->headingShift)], ...$element];
    }
}

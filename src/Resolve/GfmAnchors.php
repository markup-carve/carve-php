<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use Normalizer;

/**
 * The anchors GitHub gives the headings of one Markdown document: the export writes them, the GFM import reads them.
 *
 * @internal
 */
final class GfmAnchors
{
    /**
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * The last number tried for a repeated text.
     *
     * @var array<string, int>
     */
    private array $counts = [];

    /**
     * The anchor of a heading text before repeats are numbered: lower case, punctuation dropped, spaces as hyphens.
     */
    public function of(string $text): string
    {
        if ($this->isAscii($text)) {
            return str_replace(' ', '-', (string)preg_replace('/[^a-z0-9_ -]+/', '', strtolower($text)));
        }
        $lower = mb_strtolower($this->normal($text), 'UTF-8');

        return str_replace(' ', '-', (string)preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc} -]/u', '', $lower));
    }

    public function normal(string $text): string
    {
        if ($this->isAscii($text)) {
            return $text;
        }
        $normal = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($normal) && $normal !== '' ? $normal : $text;
    }

    private function isAscii(string $text): bool
    {
        return preg_match('/[\x80-\xFF]/', $text) !== 1;
    }

    /**
     * The anchor of the next heading: a repeat counts up until the anchor is free, as in 0.1.
     */
    public function next(string $base): string
    {
        $anchor = $base;
        while (isset($this->taken[$anchor])) {
            $this->counts[$base] = ($this->counts[$base] ?? 0) + 1;
            $anchor = $base . '-' . $this->counts[$base];
        }
        $this->taken[$anchor] = true;

        return $anchor;
    }
}

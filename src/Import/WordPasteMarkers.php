<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * @internal
 */
final class WordPasteMarkers
{
    /**
     * @var string
     */
    private const ROMAN = '/^(?=[IVXLCDM]+$)M{0,3}(CM|CD|D?C{0,3})(XC|XL|L?X{0,3})(IX|IV|V?I{0,3})$/i';

    /**
     * @var array<string, int>
     */
    private const VALUES = ['I' => 1, 'V' => 5, 'X' => 10, 'L' => 50, 'C' => 100, 'D' => 500, 'M' => 1000];

    public function __construct(private readonly PasteStyles $styles)
    {
    }

    public function item(HtmlNode $node): ?WordPasteItem
    {
        if (!$node->isElement() || ($node->name !== 'p' && preg_match('/^h[1-6]$/', $node->name) !== 1)) {
            return null;
        }
        $value = $this->styles->last($node, 'mso-list');
        if ($value === null || preg_match('/\b(l\d+)\s+level(\d+)\s+(lfo\d+)\b/i', $value, $match) !== 1) {
            return null;
        }
        $marker = $this->marker($node);
        $item = new WordPasteItem($match[1] . ':' . $match[3], max(1, (int)$match[2]), $marker, 'ul', null, null, null);

        return $this->resolve($item);
    }

    public function resolve(WordPasteItem $item, ?string $hint = null): WordPasteItem
    {
        $parts = $this->parts($item->marker);
        if ($parts === null) {
            return $item->withMarker('ul', null, null, null);
        }
        [$value, $delimiter] = $parts;
        if (ctype_digit($value)) {
            return $item->withMarker('ol', null, $delimiter, (int)$value);
        }
        $roman = preg_match(self::ROMAN, $value) === 1
            && ($hint === 'i' || $hint === 'I' || (($hint !== 'a' && $hint !== 'A')
                && (strlen($value) > 1 || strtoupper($value) === 'I')));
        $upper = strtoupper($value) === $value;
        $style = $roman ? ($upper ? 'I' : 'i') : ($upper ? 'A' : 'a');
        $start = $roman ? $this->roman($value) : $this->alphabetic($value);

        return $item->withMarker('ol', $style, $delimiter, $start);
    }

    public function hint(WordPasteItem $item, ?WordPasteItem $next): ?string
    {
        if ($next === null || $next->key !== $item->key || $next->level !== $item->level) {
            return null;
        }
        $first = $this->parts($item->marker);
        $second = $this->parts($next->marker);
        if (
            $first === null || $second === null || $first[1] !== $second[1]
            || (strtoupper($first[0]) === $first[0]) !== (strtoupper($second[0]) === $second[0])
        ) {
            return null;
        }
        $upper = strtoupper($first[0]) === $first[0];
        if (
            strlen($first[0]) === 1 && strlen($second[0]) === 1 && ctype_alpha($first[0])
            && ctype_alpha($second[0]) && $this->alphabetic($second[0]) === $this->alphabetic($first[0]) + 1
        ) {
            return $upper ? 'A' : 'a';
        }
        if (
            strlen($first[0]) === 1 && strlen($second[0]) >= 2 && preg_match(self::ROMAN, $first[0]) === 1
            && preg_match(self::ROMAN, $second[0]) === 1 && $this->roman($second[0]) === $this->roman($first[0]) + 1
        ) {
            return $upper ? 'I' : 'i';
        }

        return null;
    }

    /**
     * @return array{string, string}|null
     */
    private function parts(string $marker): ?array
    {
        if (
            preg_match('/^(?:[0-9A-Za-z]+[.)]){2,}/', $marker, $compound) === 1
            && preg_match_all('/([0-9A-Za-z]+)([.)])/', $compound[0], $pieces, PREG_SET_ORDER) > 0
        ) {
            $last = $pieces[count($pieces) - 1];

            return [$last[1], $last[2]];
        }
        if (preg_match('/^\(([0-9A-Za-z]+)\)/', $marker, $match) === 1) {
            return [$match[1], ')'];
        }
        if (preg_match('/^([0-9A-Za-z]+)([.)])/', $marker, $match) === 1) {
            return [$match[1], $match[2]];
        }

        return null;
    }

    private function marker(HtmlNode $node): string
    {
        $pending = $node->children;
        while ($pending !== []) {
            $child = array_pop($pending);
            if (!$child->isElement()) {
                continue;
            }
            if (strtolower($this->styles->last($child, 'mso-list') ?? '') === 'ignore') {
                return trim($child->plain());
            }
            array_push($pending, ...$child->children);
        }

        return '';
    }

    private function roman(string $text): int
    {
        $letters = str_split(strtoupper($text));
        $value = 0;
        foreach ($letters as $at => $letter) {
            $current = self::VALUES[$letter];
            $value += $current < (self::VALUES[$letters[$at + 1] ?? ''] ?? 0) ? -$current : $current;
        }

        return $value;
    }

    private function alphabetic(string $text): int
    {
        $value = 0;
        foreach (str_split(strtoupper($text)) as $letter) {
            $value = $value * 26 + ord($letter) - 64;
        }

        return $value;
    }
}

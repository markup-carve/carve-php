<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * The HTML of BBCode items, which the HTML importer reads (C2-T-077).
 *
 * @internal
 */
final class BbcodeHtml
{
    /**
     * A block container's children: block tags stand alone, and inline runs split into paragraphs at blank lines.
     *
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $items
     */
    public function blocks(array $items): string
    {
        $out = [];
        $run = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $run[] = $item;

                continue;
            }
            if (!BbcodeTags::isBlock($item)) {
                $run[] = BbcodeTags::paragraphItem($item);

                continue;
            }
            $this->paragraphs($run, $out);
            $run = [];
            $out[] = $this->block($item);
        }
        $this->paragraphs($run, $out);

        return implode("\n", $out);
    }

    /**
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $run
     * @param array<int, string> $out
     */
    private function paragraphs(array $run, array &$out): void
    {
        $paragraphs = [[]];
        foreach ($run as $item) {
            if (!is_string($item)) {
                $paragraphs[count($paragraphs) - 1][] = $item;

                continue;
            }
            foreach ((array)preg_split(BbcodeTags::PARAGRAPH_BREAK, $item) as $index => $part) {
                if ($index > 0) {
                    $paragraphs[] = [];
                }
                $paragraphs[count($paragraphs) - 1][] = (string)$part;
            }
        }
        foreach ($paragraphs as $paragraph) {
            $html = JsText::trim($this->inline($paragraph));
            if ($html !== '') {
                $out[] = '<p>' . $html . '</p>';
            }
        }
    }

    /**
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $items
     */
    private function inline(array $items): string
    {
        $out = '';
        foreach ($items as $item) {
            $out .= is_string($item) ? self::escape($item) : $this->inlineTag($item);
        }

        return $out;
    }

    private function inlineTag(BbcodeTag $tag): string
    {
        $element = BbcodeTags::INLINE[$tag->name] ?? null;
        if ($element !== null) {
            return '<' . $element . '>' . $this->inline($tag->children) . '</' . $element . '>';
        }

        return match ($tag->name) {
            'c', 'icode' => '<code>' . self::escape($tag->text()) . '</code>',
            'noparse' => self::escape($tag->text()),
            'url' => $this->link($tag, JsText::trim($tag->value ?? $tag->text()), ''),
            'email' => $this->link($tag, JsText::trim($tag->value ?? $tag->text()), 'mailto:'),
            // C2-M-050: `[img]` states no alt text, so it writes no alt attribute and its alt text stays unknown.
            'img' => $this->image($tag),
            'youtube' => $this->youtube($tag),
            default => $this->inline($tag->children),
        };
    }

    private function link(BbcodeTag $tag, string $target, string $scheme): string
    {
        $label = $tag->value === null ? self::escape($target) : $this->inline($tag->children);

        return '<a href="' . $scheme . self::escape($target) . '">' . $label . '</a>';
    }

    private function image(BbcodeTag $tag): string
    {
        $alt = BbcodeTags::imageAlt($tag->value);

        $altAttribute = $alt === null ? '' : ' alt="' . self::escape($alt) . '"';

        return '<img src="' . self::escape(JsText::trim($tag->text())) . '"' . $altAttribute . '>';
    }

    private function youtube(BbcodeTag $tag): string
    {
        $url = self::escape(self::youtubeUrl($tag));

        return '<a href="' . $url . '">' . $url . '</a>';
    }

    private static function youtubeUrl(BbcodeTag $tag): string
    {
        // encodeURIComponent keeps `!*'()` too.
        $id = strtr(rawurlencode(JsText::trim($tag->text())), ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')']);

        return 'https://www.youtube.com/watch?v=' . $id;
    }

    private function block(BbcodeTag $tag): string
    {
        return match ($tag->name) {
            'hr' => '<hr>',
            'code' => $this->code($tag),
            'quote' => $this->quote($tag),
            'spoiler' => '<div class="spoiler">' . $this->blocks($tag->children) . '</div>',
            'center', 'left', 'right' => '<div style="text-align: ' . $tag->name . ';">' . $this->blocks($tag->children) . '</div>',
            'list' => $this->listHtml($tag),
            'table' => $this->table($tag),
            default => $this->blocks($tag->children),
        };
    }

    private function quote(BbcodeTag $tag): string
    {
        $quote = '<blockquote>' . $this->blocks($tag->children) . '</blockquote>';
        $caption = $tag->value === null ? '' : (new QuoteAttribution($tag->value))->caption;

        return $caption !== '' ? '<figure>' . $quote . '<figcaption>' . self::escape($caption) . '</figcaption></figure>' : $quote;
    }

    private function code(BbcodeTag $tag): string
    {
        $language = BbcodeTags::codeLanguage($tag);
        $class = $language !== null && $language !== '' ? ' class="language-' . self::escape($language) . '"' : '';

        return '<pre><code' . $class . '>' . self::escape(BbcodeTags::codeValue($tag)) . '</code></pre>';
    }

    /**
     * Content of a list or table outside its items, rows or cells, written before it so no text is lost.
     *
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $children
     * @param array<int, string> $kept
     */
    private function outside(array $children, array $kept): string
    {
        return $this->blocks(array_values(array_filter(
            $children,
            static fn (string|BbcodeTag $item): bool => !BbcodeTag::isTag($item, ...$kept),
        )));
    }

    private function listHtml(BbcodeTag $tag): string
    {
        $body = '';
        foreach ($tag->children as $item) {
            if (BbcodeTag::isTag($item, '*')) {
                $body .= '<li>' . $this->item($item->children) . '</li>';
            }
        }
        $value = $tag->value ?? '';
        $type = in_array($value, ['a', 'A', 'i', 'I'], true) ? ' type="' . $value . '"' : '';
        $list = $body === '' ? '' : ($value !== '' ? '<ol' . $type . '>' . $body . '</ol>' : '<ul>' . $body . '</ul>');

        return $this->outside($tag->children, ['*']) . $list;
    }

    /**
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $items
     */
    private function item(array $items): string
    {
        return BbcodeTags::itemHasBlocks($items) ? $this->blocks($items) : JsText::trim($this->inline($items));
    }

    /**
     * Rows of `[tr]` with `[td]` and `[th]` cells; a first row of header cells only is the table head.
     */
    private function table(BbcodeTag $tag): string
    {
        $before = $this->outside($tag->children, ['tr']);
        $rows = [];
        foreach ($tag->children as $row) {
            if (!BbcodeTag::isTag($row, 'tr')) {
                continue;
            }
            $before .= $this->outside($row->children, ['td', 'th']);
            $cells = [];
            foreach ($row->children as $cell) {
                if (BbcodeTag::isTag($cell, 'td', 'th')) {
                    $cells[] = $cell;
                }
            }
            $rows[] = $cells;
        }
        $first = $rows[0] ?? [];
        $head = $first !== [];
        foreach ($first as $cell) {
            $head = $head && $cell->name === 'th';
        }
        $body = implode('', array_map($this->row(...), $head ? array_slice($rows, 1) : $rows));
        $cells = array_filter($rows, static fn (array $cells): bool => $cells !== []);
        if ($cells === []) {
            return $before;
        }

        $thead = $head ? '<thead>' . $this->row($first) . '</thead>' : '';

        return $before . '<table>' . $thead . ($body !== '' ? '<tbody>' . $body . '</tbody>' : '') . '</table>';
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $cells
     */
    private function row(array $cells): string
    {
        $html = '';
        foreach ($cells as $cell) {
            $content = BbcodeTags::cellHasBlocks($cell->children)
                ? $this->blocks($cell->children)
                : JsText::trim($this->inline($cell->children));
            $html .= '<' . $cell->name . '>' . $content . '</' . $cell->name . '>';
        }

        return '<tr>' . $html . '</tr>';
    }

    private static function escape(string $value): string
    {
        return strtr($value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']);
    }
}

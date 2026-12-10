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
    private readonly BbcodeTags $tags;

    private readonly JsText $text;

    public function __construct()
    {
        $this->tags = new BbcodeTags();
        $this->text = new JsText();
    }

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
            if (!$this->tags->isBlock($item)) {
                $run[] = $this->tags->paragraphItem($item);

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
            $html = $this->text->trim($this->inline($paragraph));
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
            $out .= is_string($item) ? $this->escape($item) : $this->inlineTag($item);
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
            'c', 'icode' => '<code>' . $this->escape($tag->text()) . '</code>',
            'noparse' => $this->escape($tag->text()),
            'url' => $this->link($tag, $this->text->trim($tag->value ?? $tag->text()), ''),
            'email' => $this->link($tag, $this->text->trim($tag->value ?? $tag->text()), 'mailto:'),
            // C2-M-050: `[img]` states no alt text, so it writes no alt attribute and its alt text stays unknown.
            'img' => $this->image($tag),
            'youtube' => $this->youtube($tag),
            default => $this->inline($tag->children),
        };
    }

    private function link(BbcodeTag $tag, string $target, string $scheme): string
    {
        $label = $tag->value === null ? $this->escape($target) : $this->inline($tag->children);

        return '<a href="' . $scheme . $this->escape($target) . '">' . $label . '</a>';
    }

    private function image(BbcodeTag $tag): string
    {
        $alt = $this->tags->imageAlt($tag->value);

        $altAttribute = $alt === null ? '' : ' alt="' . $this->escape($alt) . '"';

        return '<img src="' . $this->escape($this->text->trim($tag->text())) . '"' . $altAttribute . '>';
    }

    private function youtube(BbcodeTag $tag): string
    {
        $url = $this->escape($this->youtubeUrl($tag));

        return '<a href="' . $url . '">' . $url . '</a>';
    }

    private function youtubeUrl(BbcodeTag $tag): string
    {
        // encodeURIComponent keeps `!*'()` too.
        $id = strtr(rawurlencode($this->text->trim($tag->text())), ['%21' => '!', '%2A' => '*', '%27' => "'", '%28' => '(', '%29' => ')']);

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

        return $caption !== '' ? '<figure>' . $quote . '<figcaption>' . $this->escape($caption) . '</figcaption></figure>' : $quote;
    }

    private function code(BbcodeTag $tag): string
    {
        $language = $this->tags->codeLanguage($tag);
        $class = $language !== null && $language !== '' ? ' class="language-' . $this->escape($language) . '"' : '';

        return '<pre><code' . $class . '>' . $this->escape($this->tags->codeValue($tag)) . '</code></pre>';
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
            fn (string|BbcodeTag $item): bool => !$this->isTag($item, ...$kept),
        )));
    }

    private function listHtml(BbcodeTag $tag): string
    {
        $body = '';
        foreach ($tag->children as $item) {
            if ($this->isTag($item, '*')) {
                $body .= '<li>' . $this->item($item->children) . '</li>';
            }
        }
        $value = $tag->value ?? '';
        $type = in_array($value, ['a', 'A', 'i', 'I'], true) ? ' type="' . $value . '"' : '';
        $start = ctype_digit($value) ? ' start="' . $value . '"' : '';
        // C2-T-077: any list value makes an ordered list; only a number also sets its start.
        $ordered = $value !== '';
        $list = $body === '' ? '' : ($ordered ? '<ol' . $type . $start . '>' . $body . '</ol>' : '<ul>' . $body . '</ul>');

        return $this->outside($tag->children, ['*']) . $list;
    }

    /**
     * @param array<int, string|\MarkupCarve\Carve\Import\Bbcode\BbcodeTag> $items
     */
    private function item(array $items): string
    {
        return $this->tags->itemHasBlocks($items) ? $this->blocks($items) : $this->text->trim($this->inline($items));
    }

    /**
     * Rows of `[tr]` with `[td]` and `[th]` cells; a first row of header cells only is the table head.
     */
    private function table(BbcodeTag $tag): string
    {
        $before = $this->outside($tag->children, ['tr']);
        $rows = [];
        foreach ($tag->children as $row) {
            if (!$this->isTag($row, 'tr')) {
                continue;
            }
            $before .= $this->outside($row->children, ['td', 'th']);
            $cells = [];
            foreach ($row->children as $cell) {
                if ($this->isTag($cell, 'td', 'th')) {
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
        $cells = array_filter($rows);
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
            $content = $this->tags->cellHasBlocks($cell->children)
                ? $this->blocks($cell->children)
                : $this->text->trim($this->inline($cell->children));
            $html .= '<' . $cell->name . '>' . $content . '</' . $cell->name . '>';
        }

        return '<tr>' . $html . '</tr>';
    }

    /**
     * @phpstan-assert-if-true \MarkupCarve\Carve\Import\Bbcode\BbcodeTag $item
     *
     * @param \MarkupCarve\Carve\Import\Bbcode\BbcodeTag|string $item
     * @param string ...$names
     */
    private function isTag(BbcodeTag|string $item, string ...$names): bool
    {
        return $item instanceof BbcodeTag && $item->is(...$names);
    }

    private function escape(string $value): string
    {
        return strtr($value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']);
    }
}

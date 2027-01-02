<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;
use MarkupCarve\Carve\Html\LiveValues;
use MarkupCarve\Carve\Html\OpaqueHtml;

/**
 * The HTML side of a diff (C2-H-220 to C2-H-222): diff markers, inert old regions, element slots, text runs and the
 * live ids the after render owns.
 *
 * @internal
 */
final readonly class DiffMarkup
{
    /**
     * Live attributes that must keep canonical values.
     *
     * @var string
     */
    private const LIVE_ATTRIBUTE = '/(\s)(id|name|href|for|aria-labelledby|aria-describedby|'
        . 'aria-controls|aria-owns|headers)=(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';

    /**
     * Attributes an old-only region drops (C2-H-222).
     *
     * @var string
     */
    private const INERT_ATTRIBUTE = '/\s(?:id|name|data-carve-[\w-]+|data-source-[\w-]+)="[^"]*"/';

    /**
     * Attributes that note the source of a node and say nothing of its content.
     *
     * @var string
     */
    private const ANNOTATION = '/\s(?:data-source-line|data-carve-snippet(?:-mark|-scope)?|data-carve-footnote-label)="[^"]*"/';

    /**
     * C2-H-021: a heading below level six is a `div` with the heading role.
     *
     * @var string
     */
    private const TEXT_ELEMENT = '/<(?:(p|h[1-6]|li|dt|dd)\b[^>]*|div\b[^>]*\srole="heading"[^>]*)>/';

    /**
     * HTML tag scanner that accepts quoted attributes.
     *
     * @var string
     */
    private const HTML_TAG = '~</?[A-Za-z](?:[^>"\']++|"[^"]*"|\'[^\']*\')*>~';

    /**
     * @var array<string>
     */
    private const LIVE_NAMES = [
        'id', 'name', 'href', 'for', 'aria-labelledby', 'aria-describedby',
        'aria-controls', 'aria-owns', 'headers',
    ];

    /**
     * @var string
     */
    private const INS = '<ins class="carve-diff">';

    /**
     * @var string
     */
    private const DEL = '<del class="carve-diff">';

    /**
     * Character classes of C2-H-221 in test order; the rest is the fourth class.
     *
     * @var array<string>
     */
    private const TOKEN_CLASSES = ['/[\p{L}\p{N}\p{M}]/u', '/\p{White_Space}/u', '/\p{P}/u'];

    private DiffLayout $layout;

    public function __construct()
    {
        $this->layout = new DiffLayout();
    }

    public function hasMarks(string $html): bool
    {
        return str_contains($html, self::INS) || str_contains($html, self::DEL);
    }

    /**
     * `$html` in a deletion or insertion marker; a block marker stands on its own lines around the indented block.
     */
    public function mark(DiffStepKind $kind, string $html, bool $block = false): string
    {
        if ($html === '') {
            return '';
        }
        $old = $kind === DiffStepKind::Old;
        $open = $old ? self::DEL : self::INS;
        $close = $old ? '</del>' : '</ins>';
        if (!$block) {
            return $open . $html . $close;
        }

        return $open . "\n" . $this->indent($html, 1) . "\n" . $close;
    }

    /**
     * The block lines of `$html` moved by `$level` steps; text lines and code content keep their column.
     */
    public function indent(string $html, int $level): string
    {
        return $this->layout->indent($html, $level);
    }

    /**
     * Both markers of a changed block, the old one first; an empty side (a block that renders nothing) writes no line.
     */
    public function replaced(string $before, string $after): string
    {
        $marks = [$this->mark(DiffStepKind::Old, $before, true), $this->mark(DiffStepKind::New, $after, true)];

        return implode("\n", array_filter($marks, static fn (string $html): bool => $html !== ''));
    }

    /**
     * C2-H-222: an old-only region without ids, names, carriers and source-line annotations.
     */
    public function inert(string $html): string
    {
        return $this->withoutAttributes(self::INERT_ATTRIBUTE, $html);
    }

    /**
     * `$html` without the annotations of `roundtrip` and `sourceLines`, to compare what it shows.
     */
    public function unannotated(string $html): string
    {
        return $this->withoutAttributes(self::ANNOTATION, $html);
    }

    private function withoutAttributes(string $pattern, string $html): string
    {
        return $this->replaceMatches(
            '/<[A-Za-z][^>]*>/',
            $html,
            static fn (string $tag): string => preg_replace($pattern, '', $tag) ?? $tag,
        );
    }

    /**
     * Opaque host HTML of an old-only region, as text (C2-H-222).
     */
    public function escapeHost(string $html): string
    {
        return str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($html, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * The text of a rendered paragraph, without the blocks of a long description behind it (C2-H-080).
     */
    public function paragraphText(string $html): string
    {
        $end = strpos($html, "</p>\n");

        return $this->inside($end === false ? $html : substr($html, 0, $end + strlen('</p>')));
    }

    /**
     * The content between the first start tag and the last end tag.
     */
    public function inside(string $html): string
    {
        $start = strpos($html, '>');
        $end = strrpos($html, '</');

        return $start !== false && $end !== false && $end > $start ? substr($html, $start + 1, $end - $start - 1) : $html;
    }

    /**
     * Whether two lone images are the same beside their captions and figures: a resolved source is no field of the tree.
     */
    public function sameImage(string $before, string $after): bool
    {
        $image = fn (string $html): string => trim(preg_replace(
            ['~<figcaption\b.*</figcaption>~s', '~</?figure\b[^>]*>~'],
            '',
            $this->inert($html),
        ) ?? $html);

        return $image($before) === $image($after);
    }

    public function withInside(string $html, string $value): string
    {
        $start = strpos($html, '>');
        $end = strrpos($html, '</');

        return $start !== false && $end !== false && $end > $start
            ? substr($html, 0, $start + 1) . $value . substr($html, $end) : $html;
    }

    /**
     * The element's content marked, its element kept (C2-H-220 structural parents).
     */
    public function markInside(DiffStepKind $kind, string $html): string
    {
        return $this->withInside($html, $this->mark($kind, $this->inside($html)));
    }

    /**
     * The text of a cell that holds a paragraph. C2-H-200: in a supplied tree it keeps its own element.
     */
    public function withParagraphText(string $html, string $text): string
    {
        $content = $this->inside($html);

        return $this->withInside($html, preg_match('/^<p[\s>]/', $content) ? $this->withInside($content, $text) : $text);
    }

    /**
     * A table cell on one side only. An empty one is marked too, since its element stays.
     */
    public function markCell(DiffStepKind $kind, string $html): string
    {
        $inside = $this->inside($html);
        $empty = $kind === DiffStepKind::Old ? self::DEL . '</del>' : self::INS . '</ins>';

        return $this->withInside($html, $inside === '' ? $empty : $this->mark($kind, $inside));
    }

    /**
     * The item's text, after the checkbox of a task item.
     */
    public function replaceItemText(string $html, string $value, bool $task): string
    {
        $pattern = $task ? '/^<li\b[^>]*>(?:<input\b[^>]*>)?\s*(<p\b[^>]*>)?/' : '/^<li\b[^>]*>\s*(<p\b[^>]*>)?/';
        if (!preg_match($pattern, $html, $head)) {
            return $this->replaceText($html, $value);
        }
        $start = strlen($head[0]);
        $paragraph = ($head[1] ?? '') === '' ? false : strpos($html, '</p>', $start);
        $end = $paragraph === false ? strrpos($html, '</li>') : $paragraph;

        return $end === false || $end < $start ? $html : substr($html, 0, $start) . $value . substr($html, $end);
    }

    /**
     * `$html` with the content of its first text element replaced by `$body`.
     */
    public function replaceText(string $html, string $body): string
    {
        if (!preg_match(self::TEXT_ELEMENT, $html, $match, PREG_OFFSET_CAPTURE)) {
            return $this->withInside($html, $body);
        }
        $tag = $match[1][0] ?? 'div';
        $start = $match[0][1] + strlen($match[0][0]);
        // Raw HTML in a heading can hold a `div` of its own.
        $end = $tag === 'div' ? strrpos($html, '</div>', $start) : strpos($html, '</' . $tag . '>', $start);

        return $end === false ? $html : substr($html, 0, $start) . $body . substr($html, $end);
    }

    /**
     * C2-H-221: text split into maximal runs of one character class.
     *
     * @return list<string>
     */
    public function tokens(string $text): array
    {
        preg_match_all('/./us', $text, $matches);
        $out = [];
        $run = '';
        $previous = -1;
        foreach ($matches[0] as $char) {
            $class = $this->tokenClass($char);
            if ($class !== $previous && $run !== '') {
                $out[] = $run;
                $run = '';
            }
            $run .= $char;
            $previous = $class;
        }
        if ($run !== '') {
            $out[] = $run;
        }

        return $out;
    }

    private function tokenClass(string $char): int
    {
        foreach (self::TOKEN_CLASSES as $class => $pattern) {
            if (preg_match($pattern, $char)) {
                return $class;
            }
        }

        return count(self::TOKEN_CLASSES);
    }

    /**
     * C2-H-222: the live ids of the diff outside deletions take the values of the canonical after render, when both
     * hold as many of a name; raw HTML is written out.
     */
    public function reconcile(string $html, string $canonical): string
    {
        $html = (new OpaqueHtml())->show($html);
        $canonical = (new OpaqueHtml())->show($canonical);
        $actual = $this->identityValues($html);
        $values = [];
        foreach ($this->identityValues($canonical) as $name => $expected) {
            $values[$name] = (new LiveValues($expected))->over($actual[$name]);
        }
        $seen = array_fill_keys(self::LIVE_NAMES, 0);

        $attribute = static function (string $attribute) use ($values, &$seen): string {
            if (!preg_match(self::LIVE_ATTRIBUTE, $attribute, $match)) {
                return $attribute;
            }
            $name = strtolower($match[2]);
            $index = $seen[$name]++;
            $quote = str_contains($attribute, '="') ? '"' : (str_contains($attribute, "='") ? "'" : '');

            return $match[1] . $match[2] . '=' . $quote . $values[$name][$index] . $quote;
        };

        return $this->mapLiveTags(
            $html,
            fn (string $tag): string => $this->replaceMatches(self::LIVE_ATTRIBUTE, $tag, $attribute),
        );
    }

    /**
     * `$subject` with each match of `$pattern` replaced by what `$replace` gives for it.
     *
     * @param string $pattern
     * @param string $subject
     * @param \Closure(string): string $replace
     */
    public function replaceMatches(string $pattern, string $subject, Closure $replace): string
    {
        preg_match_all($pattern, $subject, $matches, PREG_OFFSET_CAPTURE);
        $out = '';
        $at = 0;
        foreach ($matches[0] as [$text, $offset]) {
            $out .= substr($subject, $at, $offset - $at) . $replace($text);
            $at = $offset + strlen($text);
        }

        return $out . substr($subject, $at);
    }

    /**
     * @return array<string, list<string>>
     */
    private function identityValues(string $html): array
    {
        $values = array_fill_keys(self::LIVE_NAMES, []);
        $this->mapLiveTags($html, static function (string $tag) use (&$values): string {
            preg_match_all(self::LIVE_ATTRIBUTE, $tag, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($matches as $match) {
                $values[strtolower((string)$match[2])][] = $match[3] ?? $match[4] ?? $match[5] ?? '';
            }

            return $tag;
        });

        return $values;
    }

    /**
     * Visits each tag outside a generated or nested deletion.
     *
     * @param string $html
     * @param \Closure(string): string $visit
     */
    private function mapLiveTags(string $html, Closure $visit): string
    {
        preg_match_all(self::HTML_TAG, $html, $tags, PREG_OFFSET_CAPTURE);
        $out = '';
        $at = 0;
        $hidden = [];
        foreach ($tags[0] as [$tag, $offset]) {
            $out .= substr($html, $at, $offset - $at);
            $at = $offset + strlen($tag);
            if (str_starts_with($tag, '</del')) {
                array_pop($hidden);
                $out .= $tag;

                continue;
            }
            $inside = $hidden !== [] && end($hidden);
            if (str_starts_with($tag, '<del')) {
                $inside = $inside || str_contains($tag, 'class="carve-diff"');
                $hidden[] = $inside;
            }
            $out .= $inside ? $tag : $visit($tag);
        }

        return $out . substr($html, $at);
    }
}

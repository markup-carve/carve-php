<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\MarkdownConverter;
use MarkupCarve\Carve\Carve;

final class GfmAbbreviationExpansion
{
    /**
     * @var array<string, true>
     */
    private const RAW_TEXT_TAGS = ['script' => true, 'style' => true, 'textarea' => true];

    /**
     * The tags the 0.1 GFM bridge read in an expansion, and only without attributes.
     *
     * @var string
     */
    private const READ_TAG = '/\A<\/?(?:b|code|del|em|i|ins|mark|s|strong|sub|sup|u)>\z/i';

    private static ?MarkdownConverter $converter = null;

    private static ?GfmAuthoredHtmlRenderer $authored = null;

    public static function normalize(string $source): string
    {
        if (preg_match('/\A(\*\[[^\]\r\n]+\]:[ \t]*)(.*)\z/s', $source, $parts) !== 1) {
            return $source;
        }
        $expansion = $parts[2];
        if (strpbrk($expansion, '*_~`<&\\') === false) {
            return $source;
        }

        [$html, $authored] = self::inlineHtml($expansion);
        if (preg_match('/\A<p>[^<]*<\/p>\s*\z/s', $html) === 1) {
            return $parts[1] . html_entity_decode($expansion, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $marker = "\u{E000}";
        while (str_contains($html, $marker)) {
            $marker .= "\u{E001}";
        }
        [$html, $rawTags] = self::rawCodeTags($html, $expansion);
        [$html, $rawTags] = self::rawComments($html, $rawTags);
        [$html, $rawTags] = self::rawUnknownTags($html, $rawTags, $authored);
        $html = self::strikeHtml(str_replace($authored, '', $html), $marker);
        $result = Carve::importDocument($html, ['from' => 'html']);
        if ($result->codes() !== []) {
            return $source;
        }

        $normalized = self::inlineBreaks(rtrim($result->source, "\r\n"), $html);

        if ($normalized === null) {
            return $source;
        }
        $normalized = str_replace($marker, '~', $normalized);
        foreach ($rawTags as $token => $tag) {
            $normalized = str_replace($token, $tag, $normalized);
        }

        return $parts[1] . $normalized;
    }

    /**
     * The expansion is inline content: a leading block marker or tag must not open a CommonMark block.
     *
     * Authored inline HTML carries a mark; a decoded character reference can collide with it, so the count is checked.
     *
     * @param string $expansion
     *
     * @return array{string, string}
     */
    private static function inlineHtml(string $expansion): array
    {
        // An ASCII guard keeps the parser off its multibyte path; it is removed by position, so it needs no uniqueness.
        $guard = 'x ';
        $converter = self::converter();
        $renderer = self::$authored;
        assert($renderer !== null);
        $authored = "\u{E500}";
        do {
            while (str_contains($expansion, $authored)) {
                $authored .= "\u{E501}";
            }
            $renderer->mark = $authored;
            $renderer->count = 0;
            try {
                $html = rtrim((string)$converter->convert($guard . $expansion), "\r\n");
            } finally {
                $renderer->mark = '';
            }
            $collides = substr_count($html, $authored) !== $renderer->count;
            if ($collides) {
                $authored .= "\u{E501}";
            }
        } while ($collides);
        if (str_starts_with($html, '<p>' . $guard)) {
            $html = '<p>' . substr($html, strlen($guard) + 3);
        }

        return [$html, $authored];
    }

    /**
     * An HTML comment in an expansion stays raw inline HTML, as in 0.1; the HTML importer would drop it.
     *
     * @param string $html
     * @param array<string, string> $rawTags
     *
     * @return array{string, array<string, string>}
     */
    private static function rawComments(string $html, array $rawTags): array
    {
        if (!str_contains($html, '<!--')) {
            return [$html, $rawTags];
        }
        $base = "\u{E200}";
        while (str_contains($html, $base)) {
            $base .= "\u{E201}";
        }
        // Tags are matched too, so comment-like text inside a quoted attribute value stays literal.
        $pattern = '/<!--[\s\S]*?-->|<\/?[A-Za-z][A-Za-z0-9:-]*\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>/';
        $html = preg_replace_callback($pattern, static function (array $match) use (&$rawTags, $base): string {
            if (!str_starts_with($match[0], '<!--')) {
                return $match[0];
            }
            $token = $base . count($rawTags) . $base;
            $rawTags[$token] = self::rawTag($match[0]);

            return $token;
        }, $html) ?? $html;

        return [$html, $rawTags];
    }

    /**
     * Any other authored tag stays raw inline HTML, as in 0.1; the rest of the expansion is read.
     *
     * Only authored tags count: they carry the authored mark, while links and images render as unmarked tags.
     *
     * @param string $html
     * @param array<string, string> $rawTags
     * @param string $authored
     *
     * @return array{string, array<string, string>}
     */
    private static function rawUnknownTags(string $html, array $rawTags, string $authored): array
    {
        if (!str_contains($html, $authored) || !str_starts_with($html, '<p>') || !str_ends_with($html, '</p>')) {
            return [$html, $rawTags];
        }
        $inner = substr($html, 3, -4);
        if (!str_contains($inner, '<')) {
            return [$html, $rawTags];
        }
        $base = "\u{E400}";
        while (str_contains($html, $base)) {
            $base .= "\u{E401}";
        }
        $pattern = '/(?<=' . preg_quote($authored, '/') . ')(?:<\?[\s\S]*?\?>|<!\[CDATA\[[\s\S]*?\]\]>|<![A-Za-z][^>]*>'
            . '|<\/?([A-Za-z][A-Za-z0-9:-]*)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>)/u';
        preg_match_all($pattern, $inner, $found, PREG_SET_ORDER);
        $read = self::readTags(array_map(static fn (array $tag): array => [$tag[0], strtolower($tag[1] ?? '')], $found));
        $at = 0;
        $inner = preg_replace_callback($pattern, static function (array $match) use (&$rawTags, &$at, $read, $base): string {
            if ($read[$at++]) {
                return $match[0];
            }
            $token = $base . count($rawTags) . $base;
            $rawTags[$token] = self::rawTag($match[0]);

            return $token;
        }, $inner) ?? $inner;

        return ['<p>' . $inner . '</p>', $rawTags];
    }

    /**
     * Which tags are read: only properly nested pairs of attribute-less read tags. An unpaired or misnested read tag stays
     * raw, as does every opener a misnested closer crosses.
     *
     * @param array<int, array{string, string}> $tags
     *
     * @return array<int, bool>
     */
    private static function readTags(array $tags): array
    {
        $read = array_fill(0, count($tags), false);
        $open = [];
        foreach ($tags as $at => [$tag, $name]) {
            if ($name === '' || preg_match(self::READ_TAG, $tag) !== 1) {
                continue;
            }
            if (!str_starts_with($tag, '</')) {
                $open[] = [$name, $at];

                continue;
            }
            $depth = count($open) - 1;
            while ($depth >= 0 && $open[$depth][0] !== $name) {
                $depth--;
            }
            if ($depth < 0) {
                continue;
            }
            $crossed = array_splice($open, $depth);
            if (count($crossed) === 1) {
                $read[$crossed[0][1]] = true;
                $read[$at] = true;
            }
        }

        return $read;
    }

    private static function inlineBreaks(string $source, string $html): ?string
    {
        $pattern = '/<!--[\s\S]*?-->|<\/?([A-Za-z][A-Za-z0-9:-]*)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>/i';
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER);
        $tags = [];
        $protected = [];
        foreach ($matches as $match) {
            $name = strtolower($match[1] ?? '');
            if (in_array($name, ['code', 'pre', 'script', 'style', 'textarea'], true)) {
                self::updateProtectedTags($protected, $name, $match[0]);

                continue;
            }
            if ($name === 'br' && $protected === [] && !str_starts_with($match[0], '</')) {
                $tags[] = $match[0];
            }
        }
        if (count($tags) !== substr_count($source, "\\\n")) {
            return str_contains($source, "\n") ? null : $source;
        }
        foreach ($tags as $tag) {
            $at = strpos($source, "\\\n");
            if ($at === false) {
                return null;
            }
            $source = substr_replace($source, self::rawTag($tag), $at, 2);
        }

        return $source;
    }

    private static function rawTag(string $tag): string
    {
        preg_match_all('/`+/', $tag, $runs);
        $fenceLength = 1;
        foreach ($runs[0] as $run) {
            $fenceLength = max($fenceLength, strlen($run) + 1);
        }
        $fence = str_repeat('`', $fenceLength);

        return $fence . $tag . $fence . '{=html}';
    }

    /**
     * @return array{string, array<string, string>}
     */
    private static function rawCodeTags(string $html, string $expansion): array
    {
        $authored = preg_replace('/(`+)[\s\S]*?\1/', '', $expansion) ?? $expansion;
        $hasRawTag = self::hasRawTextTag($authored)
            || preg_match('/<(code|pre)\b[^>]*>[\s\S]*?<[^>]+>[\s\S]*?<\/\1>/i', $authored) === 1;
        $hasCodeSpan = preg_match('/(`+)[\s\S]*?\1/', $expansion) === 1;
        if (!$hasRawTag || $hasCodeSpan) {
            return [$html, []];
        }
        $base = "\u{E100}";
        while (str_contains($html, $base)) {
            $base .= "\u{E101}";
        }
        $pattern = '/<!--[\s\S]*?-->|<\/?([A-Za-z][A-Za-z0-9:-]*)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>/i';
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $rawTags = [];
        $output = '';
        $at = 0;
        $protected = [];
        foreach ($matches as $match) {
            $name = strtolower($match[1][0] ?? '');
            [$tag, $start] = $match[0];
            $outer = in_array($name, ['code', 'pre', 'script', 'style', 'textarea'], true);
            if ($outer || $protected !== []) {
                $token = $base . count($rawTags) . $base;
                $output .= substr($html, $at, $start - $at) . $token;
                $rawTags[$token] = self::rawTag($tag);
                $at = $start + strlen($tag);
            }
            if ($outer) {
                self::updateProtectedTags($protected, $name, $tag);
            }
        }

        return [$output . substr($html, $at), $rawTags];
    }

    private static function strikeHtml(string $html, string $marker): string
    {
        $spans = self::strikeSpans($html);
        if ($spans === []) {
            return $html;
        }
        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $out = '';
        $at = 0;
        foreach ($spans as [$start, $end]) {
            $out .= substr($html, $at, $start - $at) . $marker;
            $at = $end;
        }

        return $out . substr($html, $at);
    }

    /**
     * @return array<array{int, int}>
     */
    private static function strikeSpans(string $html): array
    {
        $pattern = '/<!--[\s\S]*?-->|<\/?([A-Za-z][A-Za-z0-9:-]*)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>/i';
        preg_match_all($pattern, $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $open = [];
        $spans = [];
        $protected = [];
        foreach ($tags as $tag) {
            $name = strtolower($tag[1][0] ?? '');
            [$text, $start] = $tag[0];
            if (in_array($name, ['code', 'pre', 'script', 'style', 'textarea'], true)) {
                self::updateProtectedTags($protected, $name, $text);

                continue;
            }
            if ($protected !== []) {
                continue;
            }
            // A tag with attributes or spaces stays raw, so it neither opens nor closes a strike.
            if (!in_array($name, ['del', 's'], true) || preg_match(self::READ_TAG, $text) !== 1) {
                continue;
            }
            $end = $start + strlen($text);
            if (str_starts_with($text, '</')) {
                $prior = end($open);
                if ($prior === false || $prior['name'] !== $name) {
                    continue;
                }
                array_pop($open);
                if ($prior['plain']) {
                    $spans[] = [$prior['start'], $prior['end']];
                    $spans[] = [$start, $end];
                }
            } elseif (!str_ends_with($text, '/>')) {
                $plain = strtolower($text) === '<' . $name . '>';
                foreach ($open as $parent) {
                    $plain = $plain && !$parent['plain'];
                }
                $open[] = ['name' => $name, 'start' => $start, 'end' => $end, 'plain' => $plain];
            }
        }

        return $spans;
    }

    private static function hasRawTextTag(string $html): bool
    {
        preg_match_all('/<!--[\s\S]*?-->|<([A-Za-z][A-Za-z0-9:-]*)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>/', $html, $tags);
        foreach ($tags[1] as $name) {
            if (isset(self::RAW_TEXT_TAGS[strtolower($name)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string> $stack
     * @param string $name
     * @param string $tag
     */
    private static function updateProtectedTags(array &$stack, string $name, string $tag): void
    {
        $top = end($stack);
        // Inside raw text only the element's own closer is a tag.
        if ($top !== false && isset(self::RAW_TEXT_TAGS[$top])) {
            if (str_starts_with($tag, '</') && $name === $top) {
                array_pop($stack);
            }

            return;
        }
        if (str_starts_with($tag, '</')) {
            if (end($stack) === $name) {
                array_pop($stack);
            }

            return;
        }
        if (!str_ends_with($tag, '/>')) {
            $stack[] = $name;
        }
    }

    public static function hasStrong(string $line): bool
    {
        if (!str_contains($line, '**') && !str_contains($line, '__')) {
            return false;
        }
        $html = (string)self::converter()->convert($line);

        return substr_count($html, '<strong>') > substr_count(strtolower($line), '<strong>');
    }

    private static function converter(): MarkdownConverter
    {
        if (self::$converter !== null) {
            return self::$converter;
        }
        $environment = new Environment(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new StrikethroughExtension());
        self::$authored = new GfmAuthoredHtmlRenderer();
        $environment->addRenderer(HtmlInline::class, self::$authored, 10);
        self::$converter = new MarkdownConverter($environment);

        return self::$converter;
    }
}

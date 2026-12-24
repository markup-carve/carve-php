<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\HtmlRenderer;
use MarkupCarve\Carve\Import\HtmlImporter;

/**
 * Internal engine type.
 *
 * @internal
 */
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

    private static ?Environment $environment = null;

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
        [$html, $rawTags] = self::rawUnknownTags($html, [], $authored);
        [$html, $rawTags] = self::rawComments($html, $rawTags);
        $html = self::strikeHtml(str_replace($authored, '', $html), $marker);
        $result = HtmlImporter::import($html, []);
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
        $environment = self::environment();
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
                $html = rtrim(self::convert($environment, $guard . $expansion), "\r\n");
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
        preg_match_all($pattern, $inner, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $tags = array_map(static fn (array $tag): array => [$tag[0][0], strtolower($tag[1][0] ?? ''), $tag[0][1]], $found);
        $read = self::readTags($tags, $inner, $authored);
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
     * Which tags are read: only properly nested, non-empty pairs of attribute-less read tags. An unpaired or misnested read
     * tag stays raw, as does every opener a misnested closer crosses.
     *
     * @param array<int, array{string, string, int}> $tags
     * @param string $html
     * @param string $authored
     *
     * @return array<int, bool>
     */
    private static function readTags(array $tags, string $html, string $authored): array
    {
        $read = array_fill(0, count($tags), false);
        $open = [];
        foreach ($tags as $at => [$tag, $name, $start]) {
            if ($name === '' || preg_match(self::READ_TAG, $tag) !== 1) {
                continue;
            }
            if (!str_starts_with($tag, '</')) {
                $open[] = [$name, $at, false];

                continue;
            }
            $opener = self::pairOpener($open, $name);
            if ($opener === null) {
                continue;
            }
            if ($name === 'del' || $name === 's') {
                foreach ($open as $i => $outer) {
                    $open[$i][2] = true;
                }
            }
            $from = $tags[$opener[1]][2] + strlen($tags[$opener[1]][0]);
            if (self::pairRead($opener, str_replace($authored, '', substr($html, $from, $start - $from)))) {
                $read[$opener[1]] = true;
                $read[$at] = true;
            }
        }

        return $read;
    }

    /**
     * An empty pair, code holding any element or comment, and a strike holding a strike stay raw.
     *
     * @param array{string, int, bool} $opener
     * @param string $content
     *
     * @return bool
     */
    private static function pairRead(array $opener, string $content): bool
    {
        if ($content === '') {
            return false;
        }
        if ($opener[0] === 'code') {
            return !str_contains($content, '<');
        }

        return !($opener[2] && ($opener[0] === 'del' || $opener[0] === 's'));
    }

    /**
     * Pops the opener a closer names, and returns it only when the closer crosses no other opener.
     *
     * @param array<int, array{string, int, bool}> $open
     * @param string $name
     *
     * @return array{string, int, bool}|null
     */
    private static function pairOpener(array &$open, string $name): ?array
    {
        $depth = count($open) - 1;
        while ($depth >= 0 && $open[$depth][0] !== $name) {
            $depth--;
        }
        if ($depth < 0) {
            return null;
        }
        $crossed = array_splice($open, $depth);

        return count($crossed) === 1 ? $crossed[0] : null;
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
        foreach ($tags as $tag) {
            $name = strtolower($tag[1][0] ?? '');
            [$text, $start] = $tag[0];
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
                $open[] = ['name' => $name, 'start' => $start, 'end' => $end, 'plain' => $plain];
            }
        }

        return $spans;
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
        $html = self::convert(self::environment(), $line);

        return substr_count($html, '<strong>') > substr_count(strtolower($line), '<strong>');
    }

    private static function convert(Environment $environment, string $markdown): string
    {
        $parser = new MarkdownParser($environment);
        $document = $parser->parse($markdown);
        if (str_contains($markdown, "\f")) {
            TrailingFormFeeds::restore($parser, false);
        }

        return (string)(new HtmlRenderer($environment))->renderDocument($document);
    }

    private static function environment(): Environment
    {
        if (self::$environment !== null) {
            return self::$environment;
        }
        $environment = new Environment(['html_input' => 'allow', 'allow_unsafe_links' => true]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new StrikethroughExtension());
        self::$authored = new GfmAuthoredHtmlRenderer();
        $environment->addRenderer(HtmlInline::class, self::$authored, 10);
        self::$environment = $environment;

        return $environment;
    }
}

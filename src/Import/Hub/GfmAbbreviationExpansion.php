<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\MarkdownConverter;
use MarkupCarve\Carve\Carve;

final class GfmAbbreviationExpansion
{
    private static ?MarkdownConverter $converter = null;

    public static function normalize(string $source): string
    {
        if (preg_match('/\A(\*\[[^\]\r\n]+\]:[ \t]*)(.*)\z/s', $source, $parts) !== 1) {
            return $source;
        }
        $expansion = $parts[2];
        if (strpbrk($expansion, '*_~`<&\\') === false) {
            return $source;
        }

        $html = rtrim((string)self::converter()->convert($expansion), "\r\n");
        if (preg_match('/\A<p>[^<]*<\/p>\s*\z/s', $html) === 1) {
            return $parts[1] . html_entity_decode($expansion, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $marker = "\u{E000}";
        while (str_contains($html, $marker)) {
            $marker .= "\u{E001}";
        }
        [$html, $rawTags] = self::rawCodeTags(self::strikeHtml($html, $marker), $expansion);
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

    private static function inlineBreaks(string $source, string $html): ?string
    {
        $pattern = '/<!--[\s\S]*?-->|<\/?([A-Za-z][A-Za-z0-9:-]*)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>/i';
        preg_match_all($pattern, $html, $matches, PREG_SET_ORDER);
        $tags = [];
        $codeDepth = 0;
        foreach ($matches as $match) {
            $name = strtolower($match[1] ?? '');
            if (in_array($name, ['code', 'pre', 'script', 'style', 'textarea'], true)) {
                $codeDepth = self::codeDepth($codeDepth, $match[0]);

                continue;
            }
            if ($name === 'br' && $codeDepth === 0 && !str_starts_with($match[0], '</')) {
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
        if (preg_match('/<(?:code|pre|script|style|textarea)\b/i', $authored) !== 1) {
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
        $depth = 0;
        foreach ($matches as $match) {
            $name = strtolower($match[1][0] ?? '');
            [$tag, $start] = $match[0];
            $outer = in_array($name, ['code', 'pre', 'script', 'style', 'textarea'], true);
            if ($outer || $depth > 0) {
                $token = $base . count($rawTags) . $base;
                $output .= substr($html, $at, $start - $at) . $token;
                $rawTags[$token] = self::rawTag($tag);
                $at = $start + strlen($tag);
            }
            if ($outer) {
                $depth = self::codeDepth($depth, $tag);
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
        $codeDepth = 0;
        foreach ($tags as $tag) {
            $name = strtolower($tag[1][0] ?? '');
            [$text, $start] = $tag[0];
            if (in_array($name, ['code', 'pre', 'script', 'style', 'textarea'], true)) {
                $codeDepth = self::codeDepth($codeDepth, $text);

                continue;
            }
            if ($codeDepth > 0) {
                continue;
            }
            if (!in_array($name, ['del', 's', 'strike'], true)) {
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
                $open[] = ['name' => $name, 'start' => $start, 'end' => $end, 'plain' => strtolower($text) === '<' . $name . '>'];
            }
        }

        return $spans;
    }

    private static function codeDepth(int $depth, string $tag): int
    {
        if (str_starts_with($tag, '</')) {
            return max(0, $depth - 1);
        }

        return str_ends_with($tag, '/>') ? $depth : $depth + 1;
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
        self::$converter = new MarkdownConverter($environment);

        return self::$converter;
    }
}

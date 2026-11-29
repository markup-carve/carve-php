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

        $html = (string)self::converter()->convert($expansion);
        if (preg_match('/\A<p>[^<]*<\/p>\s*\z/s', $html) === 1) {
            return $parts[1] . html_entity_decode($expansion, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $marker = str_contains($expansion, "\u{E000}") ? "\u{E001}" : "\u{E000}";
        $html = preg_replace('/<\/?(?:del|s|strike)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>/i', $marker, $html) ?? $html;
        $result = Carve::importDocument($html, ['from' => 'html']);
        if ($result->codes() !== []) {
            return $source;
        }

        return $parts[1] . str_replace($marker, '~', rtrim($result->source, "\r\n"));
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

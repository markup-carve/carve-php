<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use DOMDocument;
use DOMElement;
use DOMXPath;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Slug;

/**
 * Exact fragment targets and unique case-only heading aliases in rendered HTML.
 *
 * @internal
 */
final class HeadingTargets
{
    /**
     * @return array{0: array<string, true>, 1: array<string, string|null>}
     */
    public static function fromHtml(string $html): array
    {
        $document = new DOMDocument();
        $before = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
        $ids = [];
        $xpath = new DOMXPath($document);
        $query = '//*[@id][not(ancestor::template)] | //a[@name][not(ancestor::template)]';
        foreach ($xpath->query($query) ?: [] as $element) {
            if (!$element instanceof DOMElement) {
                continue;
            }
            if ($element->hasAttribute('id')) {
                $ids[$element->getAttribute('id')] = true;
            }
            if ($element->localName === 'a' && $element->hasAttribute('name')) {
                $ids[$element->getAttribute('name')] = true;
            }
        }
        $aliases = [];
        $headings = '//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][@id]'
            . ' | //section[@id][./h1 or ./h2 or ./h3 or ./h4 or ./h5 or ./h6]';
        foreach ($xpath->query($headings) ?: [] as $heading) {
            if (!$heading instanceof DOMElement) {
                continue;
            }
            $id = $heading->getAttribute('id');
            $plain = $heading->textContent;
            if ($heading->localName === 'section') {
                foreach ($heading->childNodes as $child) {
                    if ($child instanceof DOMElement && preg_match('/^h[1-6]$/D', $child->tagName) === 1) {
                        $plain = $child->textContent;

                        break;
                    }
                }
            }
            if (preg_match('/-(?:[2-9]|[1-9]\d+)$/D', $id) === 1 && $id !== Slug::of($plain, HeadingIds::KeepCase)) {
                continue;
            }
            $key = function_exists('mb_strtolower') ? mb_strtolower($id, 'UTF-8') : strtolower($id);
            $aliases[$key] = array_key_exists($key, $aliases) && $aliases[$key] !== $id ? null : $id;
        }

        return [$ids, $aliases];
    }
}

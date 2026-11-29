<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlNode;

/**
 * Preserve the 0.1 GFM abbreviation extension through the HTML hub. CommonMark treats its definitions as text and
 * the authored abbr tags as raw HTML, although the HTML importer can already read both semantic forms.
 */
final class GfmAbbreviations
{
    public static function tags(string $html): string
    {
        if (stripos($html, 'abbr') === false) {
            return $html;
        }

        return preg_replace_callback(
            '/<span data-carve-raw="html">([^<]*)<\/span>/',
            static function (array $match): string {
                $tag = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                return preg_match('/\A<\/?abbr(?:\s[^<>]*)?\s*\/?>\z/i', $tag) === 1 ? $tag : $match[0];
            },
            $html,
        ) ?? $html;
    }

    /**
     * Only a source line that was an unescaped abbreviation definition may replace the CommonMark paragraph. This
     * prevents a literal escaped asterisk or text from an HTML entity from gaining definition semantics.
     */
    public static function definitions(HtmlNode $root, string $source): void
    {
        if (!str_contains($source, '*[')) {
            return;
        }
        preg_match_all('/^ {0,3}(\*\[[^\]\r\n]+\]:[^\r\n]*)$/m', $source, $matches);
        $eligible = array_count_values($matches[1]);
        if ($eligible === []) {
            return;
        }
        foreach ($root->children as $i => $node) {
            if (!$node->isElement('p') || count($node->children) !== 1 || !$node->children[0]->isText()) {
                continue;
            }
            $definition = $node->children[0]->name;
            if (($eligible[$definition] ?? 0) === 0) {
                continue;
            }
            $tree = json_decode(Carve::toJson($definition), true);
            $children = is_array($tree) ? ($tree['children'] ?? null) : null;
            if (
                !is_array($children) || count($children) !== 1 || !is_array($children[0])
                || ($children[0]['type'] ?? null) !== 'abbreviation_def'
            ) {
                continue;
            }
            --$eligible[$definition];
            $template = new HtmlNode(HtmlNode::ELEMENT, 'template', ['data-carve-abbreviations' => '']);
            $text = new HtmlNode(HtmlNode::TEXT, $definition);
            $template->content = [$text];
            $template->parent = $root;
            $text->parent = $template;
            $root->children[$i] = $template;
        }
    }
}

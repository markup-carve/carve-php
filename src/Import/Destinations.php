<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * C2-M-050: the spelling of the destination and the title of an imported link or image.
 */
final class Destinations
{
    /**
     * @var string
     */
    private const WHITESPACE = " \t\n\r";

    /**
     * A destination holds no whitespace (C2-I-067), so it is removed at the edges and percent-encoded elsewhere.
     */
    public static function spelled(string $url): string
    {
        if (!self::holdsWhitespace($url)) {
            return $url;
        }

        return strtr(trim($url, self::WHITESPACE), [' ' => '%20', "\t" => '%09', "\n" => '%0A', "\r" => '%0D']);
    }

    public static function holdsWhitespace(string $url): bool
    {
        return strpbrk($url, self::WHITESPACE) !== false;
    }

    /**
     * A link tail stands on one line (C2-I-069), so each line break in a title is read as a space.
     */
    public static function title(HtmlNode $node, ImportContext $context): ?string
    {
        $title = $node->attr('title');
        if ($title === null || $context->titleLines || strpbrk($title, "\n\r") === false) {
            return $title;
        }
        $id = spl_object_id($node);
        if (!isset($context->joinedTitles[$id])) {
            $context->report($node, 'import-whitespace-normalized', 'Line break in a title read as a space');
            $context->joinedTitles[$id] = $node;
        }

        return str_replace(["\r\n", "\r", "\n"], ' ', $title);
    }

    /**
     * The `#ID` of a definition that stays is a destination, so it is spelled as one in each of its references.
     *
     * @param-out array<array<string, mixed>> $children
     *
     * @param array<array<string, mixed>> $children
     * @param array<array<string, mixed>> $definitions
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array<array<string, mixed>> The definitions with their spelled destinations.
     */
    public static function spellAnchors(array &$children, array $definitions, ImportContext $context): array
    {
        $spelled = [];
        foreach ($definitions as $i => $definition) {
            $href = J::str($definition, 'href');
            if (self::holdsWhitespace($href)) {
                $definitions[$i]['href'] = $spelled[J::str($definition, 'key')] = self::spelled($href);
            }
        }
        if ($spelled !== []) {
            $blocks = $children;
            $footnotes = $context->footnotes;
            self::spellReferences($blocks, $spelled);
            self::spellReferences($footnotes, $spelled);
            $children = ReferenceForms::checkedBlocks($blocks);
            $context->footnotes = ReferenceForms::checkedBlocks($footnotes);
        }

        return $definitions;
    }

    /**
     * @param array<mixed> $node
     * @param array<string> $spelled The destinations by reference key.
     */
    private static function spellReferences(array &$node, array $spelled): void
    {
        $field = match ($node['type'] ?? null) {
            'link' => 'href',
            'image' => 'src',
            default => null,
        };
        $key = $node['key'] ?? null;
        if ($field !== null && isset($node[$field]) && is_string($key) && isset($spelled[$key])) {
            $node[$field] = $spelled[$key];
        }
        foreach ($node as &$value) {
            if (is_array($value)) {
                self::spellReferences($value, $spelled);
            }
        }
        unset($value);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Text;

/**
 * A definition ends with its line, so one whose emphasis, strike, link or tag runs on into the next line is paragraph
 * text, as carve-js reads it. The parser starts a definition before inline content is read, so such a line is escaped.
 *
 * @internal
 */
final class GfmAbbreviationSpans
{
    public function protect(string $input): string
    {
        if (!str_contains($input, '*[')) {
            return $input;
        }
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $input) ?: [];
        $fence = '';
        $until = 0;
        $html = new HtmlBlockLines();
        foreach ($lines as $i => $line) {
            $body = rtrim($line, "\r\n");
            if (GfmAbbreviationCodeFold::inFence($body, $fence) || $html->holds($body) || $i < $until) {
                continue;
            }
            $definition = GfmDefinitionLine::read($body);
            if ($definition === null) {
                continue;
            }
            $texts = [$definition->content];
            for ($until = $i + 1; isset($lines[$until]); $until++) {
                $text = $definition->continued(rtrim($lines[$until], "\r\n"));
                if ($text === null) {
                    break;
                }
                $texts[] = $text;
            }
            foreach ($this->crossed($texts) as $at) {
                $offset = $at === 0 ? strlen($definition->prefix) : strpos($lines[$i + $at], '*[');
                $lines[$i + $at] = substr_replace($lines[$i + $at], '\\', (int)$offset, 0);
            }
        }

        return implode('', $lines);
    }

    /**
     * The definition lines of a paragraph that an inline node other than a code span leaves open.
     *
     * @param array<string> $texts
     *
     * @return array<int>
     */
    private function crossed(array $texts): array
    {
        $open = [];
        $escaped = $texts;
        foreach ($texts as $at => $text) {
            if (GfmDefinitionLine::read($text) === null) {
                continue;
            }
            $escaped[$at] = '\\' . $text;
            if (isset($texts[$at + 1]) && strpbrk(substr($text, (int)strpos($text, ']:')), '*_~[<') !== false) {
                $open[] = $at;
            }
        }
        // The `*` of a definition can close or open emphasis itself, which leaves its line a definition.
        foreach ([$escaped, $texts] as $read) {
            $whole = $open === [] ? [] : $this->wholeEnds($read);
            $open = array_filter($open, static fn (int $at): bool => !isset($whole[$at + 1]));
        }

        return $open;
    }

    /**
     * The lines that no inline node carries on from the line before.
     *
     * @param array<string> $texts
     *
     * @return array<int, true>
     */
    private function wholeEnds(array $texts): array
    {
        // A word before a space, so it is text in a paragraph and an attribute in a tag.
        $mark = 'carvebreak';
        while (str_contains(implode('', $texts), $mark)) {
            $mark .= 'x';
        }
        $source = $texts[0];
        for ($at = 1; isset($texts[$at]); $at++) {
            $source .= "\n" . $mark . $at . ' ' . $texts[$at];
        }
        $whole = [];
        foreach (GfmAbbreviationExpansion::document($source)->iterator() as $node) {
            if ($node instanceof Code || ($node instanceof Text && $node->parent() instanceof Paragraph)) {
                preg_match_all('/' . $mark . '([0-9]+) /', $node->getLiteral(), $found);
                $whole += array_fill_keys(array_map(intval(...), $found[1]), true);
            }
        }

        return $whole;
    }
}

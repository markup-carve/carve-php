<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Ends a head or colgroup where the HTML parser pops it (C2-M-081).
 *
 * @internal
 */
final class TextPopEnds
{
    /**
     * A source run that does not pop a head or colgroup: whitespace, a character reference to whitespace, or a tag,
     * comment, bogus comment or doctype token. A comment or tag that the end of the input cuts off counts too: the
     * tokenizer keeps such a comment and drops such a tag.
     *
     * @var string
     */
    private const INSIDE_POPPABLE = '[ \t\n\f\r]+'
        . '|&(?:#0*(?:9|1[02]|32)(?![0-9]);?|#[xX]0*(?:9|[aAcC]|20)(?![0-9a-fA-F]);?|(?-i:Tab;|NewLine;))|'
        . SourceLocations::MARKUP_TOKEN . '|<!--(?:-?>|.*?(?:--!?>|\z))|<[!?][^>]*(?:>|\z)|<\/>'
        . '|<\/?[A-Za-z](?:[^>"\']++|"[^"]*(?:"|\z)|\'[^\']*(?:\'|\z))*\z';

    /**
     * Start tags the HTML parser handles without popping a head or colgroup.
     *
     * @var array<string, array<string>>
     */
    private const KEEPS_POPPABLE = [
        'head' => [
            'base', 'basefont', 'bgsound', 'link', 'meta', 'title', 'noscript', 'noframes', 'style', 'script',
            'template', 'head', 'html',
        ],
        'colgroup' => ['col', 'template', 'html'],
    ];

    public function __construct(private readonly string $html)
    {
    }

    /**
     * The HTML parser inserts whitespace into a head or colgroup and pops it at the first other character, so the
     * element ends where that character starts (C2-M-081, the end rule of carve-rs#5523). Whitespace, whitespace
     * character references, markup tokens it keeps and child elements stay inside the element.
     */
    public function end(HtmlNode $node): void
    {
        if ($node->contentStart < 0 || $node->foreign || !$node->isElement() || !isset(self::KEEPS_POPPABLE[$node->name])) {
            return;
        }
        $children = array_values(array_filter($node->children, static fn (HtmlNode $child): bool => $child->sourceStart >= 0));
        $next = 0;
        $at = $node->contentStart;
        while ($at < $node->sourceCloseStart) {
            if (isset($children[$next]) && $at >= $children[$next]->sourceStart) {
                $child = $children[$next++];
                // An HTML parser without HTML5 tree construction may nest an element the head or colgroup cannot hold.
                if ($child->isElement() && !in_array($child->name, self::KEEPS_POPPABLE[$node->name], true)) {
                    $at = $child->sourceStart;

                    break;
                }
                $at = max($at, $child->sourceEnd);

                continue;
            }
            if (
                preg_match('~' . self::INSIDE_POPPABLE . '~Ais', $this->html, $match, 0, $at) !== 1
                || $this->tagPops($node->tag(), $match[0])
            ) {
                break;
            }
            $at += strlen($match[0]);
        }
        if ($at < $node->sourceCloseStart) {
            $node->sourceEnd = $at;
            $node->sourceCloseStart = $at;
        }
    }

    private function tagPops(string $element, string $token): bool
    {
        if (!str_ends_with($token, '>') || preg_match('~^<(/?)([A-Za-z][A-Za-z0-9:-]*)~', $token, $name) !== 1) {
            return false;
        }
        $tag = strtolower($name[2]);
        if ($name[1] === '/') {
            return $element === 'head' ? in_array($tag, ['body', 'html', 'br'], true) : !in_array($tag, ['col', 'template'], true);
        }

        return !in_array($tag, self::KEEPS_POPPABLE[$element] ?? [], true);
    }
}

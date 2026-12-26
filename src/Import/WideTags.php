<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Dom\HTMLDocument;

/**
 * Reads tags with many attributes in linear time: PHP's HTML parser compares each new attribute name with all names of
 * the tag. It gets such a tag with its first attributes and a mark, and the others in elements of their own.
 *
 * @internal
 */
final class WideTags
{
    /**
     * The number of attributes in one part.
     *
     * @var int
     */
    private const PART = 64;

    /**
     * The parser looks each new name up among all names of its document, so no document gets many parts.
     *
     * @var int
     */
    private const PARTS_PER_DOCUMENT = 16;

    /**
     * One attribute and what stands in front of it, as the HTML tokenizer reads them. A value whose quote is still
     * open matches nothing.
     *
     * @var string
     */
    private const ATTRIBUTE = '(?:[ \t\n\f\r/]*+[^ \t\n\f\r/>][^ \t\n\f\r/>=]*+'
        . '(?>[ \t\n\f\r]*+=[ \t\n\f\r]*+(?:"[^"]*+"|\'[^\']*+\'|[^ \t\n\f\r>"\'][^ \t\n\f\r>]*+|(?=>))'
        . '|(?![ \t\n\f\r]*+=)))';

    /**
     * Elements whose attributes the parser itself reads or compares.
     *
     * @var string
     */
    private const READ_BY_PARSER = '(?!(?:html|body|meta|input|template|annotation-xml|select|option|'
        . 'a|b|big|code|em|font|i|nobr|s|small|strike|strong|tt|u)[ \t\n\f\r/])';

    /**
     * The input with the tags in short form.
     */
    public readonly string $html;

    private readonly string $mark;

    /**
     * The name and the parts of each tag in short form.
     *
     * @var list<array{0: string, 1: list<string>}>
     */
    private array $tags = [];

    /**
     * The tags found on an element. The parser can copy an element, so a count would hide a tag that is missing.
     *
     * @var array<int, true>
     */
    private array $restored = [];

    private function __construct(string $html, int $offset)
    {
        $mark = 'carve-wide-tag';
        while (stripos($html, $mark) !== false) {
            $mark .= '-x';
        }
        $this->mark = $mark;
        $out = '';
        $copied = 0;
        for ($at = $offset; $at !== null; $at = self::next($html, $copied)) {
            [$name, $parts, $end] = self::read($html, $at);
            $out .= substr($html, $copied, $at - $copied) . '<' . $name . $parts[0] . ' ' . $mark . '=' . count($this->tags) . ' ';
            $this->tags[] = [strtolower($name), $parts];
            $copied = $end;
        }
        $this->html = $out . substr($html, $copied);
    }

    /**
     * Null when no tag has many attributes, or when the short form could be read in another encoding.
     */
    public static function of(string $html): ?self
    {
        $offset = self::next($html, 0);

        return $offset === null || self::changesEncoding($html, $offset) ? null : new self($html, $offset);
    }

    /**
     * The parser looks for a `<meta>` with an encoding in the first 1024 bytes only, and a short form moves later ones
     * there. In every encoding a `<meta>` can name, ASCII without shift and escape characters is itself.
     */
    private static function changesEncoding(string $html, int $offset): bool
    {
        $meta = strripos($html, '<meta');

        return $meta !== false && ($meta > $offset || preg_match('/[\x80-\xff\x0e\x0f\x1b]/', $html) === 1);
    }

    private static function next(string $html, int $offset): ?int
    {
        // The search goes on behind a tag with fewer attributes, not inside it.
        $pattern = '~<' . self::READ_BY_PARSER . '[a-z][^ \t\n\f\r/>]*+' . self::ATTRIBUTE . '{0,' . self::PART . '}+'
            . '(?:' . self::ATTRIBUTE . '|(*SKIP)(*FAIL))~i';

        return preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $offset) === 1 ? $match[0][1] : null;
    }

    /**
     * @return array{0: string, 1: list<string>, 2: int} The name, the parts and the end of the last attribute.
     */
    private static function read(string $html, int $at): array
    {
        $name = substr($html, $at + 1, strcspn($html, " \t\n\f\r/>", $at + 1));
        $end = $at + 1 + strlen($name);
        $parts = [];
        while (preg_match('~\G' . self::ATTRIBUTE . '{1,' . self::PART . '}+~', $html, $match, 0, $end) === 1) {
            $parts[] = $match[0];
            $end += strlen($match[0]);
        }

        return [$name, $parts, $end];
    }

    /**
     * Gives the elements below `$root` all their attributes. False when a mark did not end up on the element it was
     * written for, such as one in a comment: then the short form cannot stand for the input. The content of a template
     * is parsed twice, so no mark in there counts.
     */
    public function restore(HtmlNode $root): bool
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (isset($node->attrs[$this->mark]) && !$this->restoreElement($node)) {
                return false;
            }
            array_push($pending, ...$node->children);
        }

        return count($this->restored) === count($this->tags);
    }

    private function restoreElement(HtmlNode $node): bool
    {
        $index = (int)$node->attrs[$this->mark];
        [$name, $parts] = $this->tags[$index] ?? ['', []];
        if ($node->foreign || $node->name !== $name) {
            return false;
        }
        unset($node->attrs[$this->mark]);
        $attributes = $this->attributes($parts);
        if ($node->attrs !== $attributes[0]) {
            return false;
        }
        $all = [];
        foreach ($attributes as $part) {
            // The first attribute of a name counts. A sum in the property itself would copy the array each time.
            $all += $part;
        }
        $node->attrs = $all;
        $this->restored[$index] = true;

        return true;
    }

    /**
     * @param list<string> $parts
     *
     * @return list<array<string, string>>
     */
    private function attributes(array $parts): array
    {
        $attributes = [];
        foreach (array_chunk($parts, self::PARTS_PER_DOCUMENT) as $some) {
            $body = HTMLDocument::createEmpty()->createElement('body');
            $body->innerHTML = '<p ' . implode('></p><p ', $some) . '></p>';
            foreach ($body->children as $element) {
                $attributes[] = HtmlParser::attributes($element);
            }
        }

        return $attributes;
    }
}

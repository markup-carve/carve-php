<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * libxml below 2.14 ends a tag or attribute name at a character such as `|`, and drops an attribute that starts with
 * one or follows a slash. The HTML tokenizer keeps them, so libxml gets a placeholder for such a name.
 *
 * @internal
 */
final class LegacyTagNames
{
    /**
     * @var string
     */
    private const TAG_NAME = '[a-zA-Z][\w:.\-]*+';

    /**
     * @var string
     */
    private const ATTRIBUTE_NAME = '[a-zA-Z_:.][\w:.\-]*+';

    /**
     * HTML whitespace for a character class; `\s` also matches a vertical tab.
     *
     * @var string
     */
    private const SPACE = " \t\n\f\r";

    /**
     * An open quote matches nothing, so the tag stays as it is.
     *
     * @var string
     */
    private const VALUE = '(?:[' . self::SPACE . ']*+=[' . self::SPACE . ']*+(?:"[^"]*+"|\'[^\']*+\'|(?!["\'])[^' . self::SPACE . '>]*+)'
        . '|(?![' . self::SPACE . ']*+=))';

    /**
     * The names by placeholder.
     *
     * @var array<string, string>
     */
    private array $names = [];

    /**
     * @var array<string, string>
     */
    private array $placeholders = [];

    /**
     * @param string $prefix Starts no name of the input.
     */
    public function __construct(private string $prefix)
    {
    }

    /**
     * @param string $html
     * @param array<string> $rawText The elements whose content is text.
     */
    public function hide(string $html, array $rawText): string
    {
        $space = self::SPACE;
        $plain = "(?:[$space]++|\/(?=>)|" . self::ATTRIBUTE_NAME . self::VALUE . ')*+';
        if (preg_match('/<\/?' . self::TAG_NAME . $plain . '(?!>|\z)/', $html) !== 1) {
            return $html;
        }
        $attributes = "(?:[$space\/]++|[^$space\/>][^$space\/>=]*+" . self::VALUE . ')*+';
        $raw = '<(' . implode('|', $rawText) . ")(?=[$space\/>])$attributes>.*?(?=<\/\\1[$space\/>]|\z)";

        // A tag open at the end of the input, in a quote or not, holds every later `<`.
        return preg_replace_callback(
            "/(?:<!--.*?(?:-->|\z)|<\?[^>]*+|$raw)(*SKIP)(*FAIL)|(<\/?)([a-z][^$space\/>]*+)($attributes)(?:>|(*COMMIT)(*FAIL))/is",
            $this->tag(...),
            $html,
        ) ?? $html;
    }

    public function original(string $name): string
    {
        return $this->names[$name] ?? $name;
    }

    /**
     * @param array<string, string> $attributes
     *
     * @return array<string, string>
     */
    public function originals(array $attributes): array
    {
        if ($this->names === []) {
            return $attributes;
        }
        $named = [];
        foreach ($attributes as $name => $value) {
            $named[$this->original((string)$name)] = $value;
        }

        return $named;
    }

    /**
     * @param array<string> $match
     */
    private function tag(array $match): string
    {
        $name = $match[2] . $this->name($match[3], self::TAG_NAME);
        if ($match[2] === '</') {
            // HTML ignores these attributes; libxml ends the tag at a `>` in a quoted value.
            return $name . '>';
        }
        $attributes = preg_replace_callback(
            sprintf('/[%1$s\/]*+([^%1$s\/>][^%1$s\/>=]*+)(%2$s)/', self::SPACE, self::VALUE),
            $this->attribute(...),
            $match[4],
        );

        return $name . ($attributes ?? $match[4]) . '>';
    }

    /**
     * @param array<string> $match
     */
    private function attribute(array $match): string
    {
        $value = ltrim($match[2], self::SPACE);

        // libxml would read a form feed before the value as its start.
        return ' ' . $this->name($match[1], self::ATTRIBUTE_NAME)
            . ($value === '' ? '' : '=' . ltrim(substr($value, 1), self::SPACE));
    }

    private function name(string $name, string $readable): string
    {
        if (preg_match('/\A' . $readable . '\z/', $name) === 1) {
            return $name;
        }
        $name = str_replace("\0", "\u{FFFD}", strtolower($name));
        if (!isset($this->placeholders[$name])) {
            $placeholder = $this->prefix . count($this->names);
            $this->placeholders[$name] = $placeholder;
            $this->names[$placeholder] = $name;
        }

        return $this->placeholders[$name];
    }
}

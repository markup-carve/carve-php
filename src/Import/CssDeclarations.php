<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * C2-M-041: a `style` read as CSS declarations, split at each `;` with empty pieces skipped.
 *
 * @internal
 */
final class CssDeclarations
{
    /**
     * @var string
     */
    private const WS = " \t\n\f\r";

    /**
     * @var array<\MarkupCarve\Carve\Import\CssDeclaration>
     */
    public readonly array $all;

    public function __construct(string $style)
    {
        $all = [];
        foreach (explode(';', $style) as $piece) {
            $text = trim($piece, self::WS);
            if ($text !== '') {
                $all[] = $this->declaration($text);
            }
        }
        $this->all = $all;
    }

    /**
     * The declaration of `$property` that applies: the last one marked important, or else the last one.
     */
    public function applying(string $property): ?CssDeclaration
    {
        $last = null;
        $important = null;
        foreach ($this->all as $declaration) {
            if ($declaration->name !== $property) {
                continue;
            }
            if ($declaration->important) {
                $important = $declaration;
            } else {
                $last = $declaration;
            }
        }

        return $important ?? $last;
    }

    /**
     * The declarations of other properties, each as written without surrounding whitespace, joined with `; `.
     *
     * @param array<string> $properties
     */
    public function without(array $properties): string
    {
        $kept = [];
        foreach ($this->all as $declaration) {
            if (!in_array($declaration->name, $properties, true)) {
                $kept[] = $declaration->text;
            }
        }

        return implode('; ', $kept);
    }

    private function declaration(string $text): CssDeclaration
    {
        $colon = strpos($text, ':');
        if ($colon === false) {
            return new CssDeclaration('', '', false, $text);
        }
        $value = trim(substr($text, $colon + 1), self::WS);
        $important = preg_match('/\A(.*?)[ \t\n\f\r]*![ \t\n\f\r]*important\z/is', $value, $m) === 1;

        return new CssDeclaration(
            strtolower(trim(substr($text, 0, $colon), self::WS)),
            $important ? $m[1] : $value,
            $important,
            $text,
        );
    }
}

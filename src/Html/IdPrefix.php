<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * C2-H-223: map identifiers only at the HTML output boundary.
 *
 * @internal
 */
final class IdPrefix
{
    /**
     * @var array<string, true>
     */
    private const REFERENCES = [
        'aria-describedby' => true,
        'aria-labelledby' => true,
        'aria-controls' => true,
        'aria-owns' => true,
        'aria-activedescendant' => true,
        'aria-details' => true,
        'aria-errormessage' => true,
        'aria-flowto' => true,
        'for' => true,
        'headers' => true,
        'list' => true,
        'form' => true,
        'itemref' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const NAMED_ELEMENTS = [
        'a' => true,
        'img' => true,
        'form' => true,
        'embed' => true,
        'iframe' => true,
        'object' => true,
    ];

    public static function map(string $prefix, string $name, string $value, ?string $element = null): string
    {
        if ($prefix === '') {
            return $value;
        }
        $key = strtolower($name);
        if ($key === 'id' || ($key === 'name' && $element !== null && isset(self::NAMED_ELEMENTS[strtolower($element)]))) {
            return $prefix . $value;
        }
        if ($key === 'href') {
            return str_starts_with($value, '#') && strlen($value) > 1 ? '#' . $prefix . substr($value, 1) : $value;
        }
        if (isset(self::REFERENCES[$key]) && $value !== '') {
            return (string)preg_replace('/[^\t\n\f\r ]+/', $prefix . '$0', $value);
        }

        return $value;
    }
}

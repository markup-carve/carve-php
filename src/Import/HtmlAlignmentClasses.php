<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\CarveOptionError;

/**
 * Read the PHP-only mapping before the normative importer options are checked.
 *
 * @internal
 */
final class HtmlAlignmentClasses
{
    /**
     * Recognized CSS text-align values, including those the host has not mapped to a class.
     *
     * @var array<string, true>
     */
    private const CSS_VALUES = [
        'left' => true,
        'center' => true,
        'right' => true,
        'start' => true,
        'end' => true,
        'justify' => true,
        'justify-all' => true,
        'match-parent' => true,
        'inherit' => true,
        'initial' => true,
        'unset' => true,
        'revert' => true,
        'revert-layer' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const CSS_GLOBAL_VALUES = [
        'inherit' => true,
        'initial' => true,
        'unset' => true,
        'revert' => true,
        'revert-layer' => true,
    ];

    /**
     * The caller's class for each supported alignment value.
     *
     * @var array<string, string>
     */
    private array $classes = [];

    /**
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function take(array &$options): void
    {
        $classes = $options['alignmentClasses'] ?? [];
        unset($options['alignmentClasses']);
        if (!is_array($classes)) {
            throw new CarveOptionError('alignmentClasses', 'expected a map of alignment values to class names');
        }
        $out = [];
        foreach ($classes as $alignment => $class) {
            if (
                !is_string($alignment) || !in_array(strtolower($alignment), ['left', 'center', 'right'], true)
                || !is_string($class) || preg_match('/^[^\s\p{Cc}]+$/uD', $class) !== 1
            ) {
                throw new CarveOptionError('alignmentClasses', 'expected left, center or right mapped to one class name');
            }
            $out[strtolower($alignment)] = $class;
        }

        $this->classes = $out;
    }

    /**
     * Map the effective inline declaration, honoring CSS priority and order. Unknown values retain the authored style.
     */
    public function forStyle(?string $style): ?string
    {
        if ($style === null || $this->classes === []) {
            return null;
        }
        // Strings, escapes, comments and nested CSS components can hide semicolons; keep those styles as authored.
        if (str_contains($style, '/*') || str_contains($style, '\\') || strpbrk($style, "\"'(){}[]") !== false) {
            return null;
        }
        $class = null;
        $important = false;
        foreach (explode(';', $style) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $property = strtolower(trim($parts[0]));
            if ($property !== 'text-align' && $property !== 'all') {
                continue;
            }
            $value = trim($parts[1]);
            $priority = preg_match('/\s*!\s*important\s*$/iD', $value) === 1;
            if ($important && !$priority) {
                continue;
            }
            if ($priority) {
                $value = preg_replace('/\s*!\s*important\s*$/iD', '', $value) ?? $value;
            }
            $value = strtolower(trim($value));
            if ($property === 'all') {
                if (!isset(self::CSS_GLOBAL_VALUES[$value])) {
                    continue;
                }
                $class = null;
                $important = $priority;

                continue;
            }
            if (
                !isset(self::CSS_VALUES[$value]) && !str_starts_with($value, 'var(')
                && !str_starts_with($value, 'env(') && !str_starts_with($value, '-')
            ) {
                continue;
            }
            $class = $this->classes[$value] ?? null;
            $important = $priority;
        }

        return $class;
    }
}

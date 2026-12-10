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
                || !is_string($class) || preg_match('/^[^\s]+$/uD', $class) !== 1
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
        if ($style === null || $this->classes === [] || str_contains($style, '/*')) {
            return null;
        }
        $class = null;
        $important = false;
        foreach (explode(';', $style) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2 || strtolower(trim($parts[0])) !== 'text-align') {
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
            $class = $this->classes[strtolower(trim($value))] ?? null;
            $important = $priority;
        }

        return $class;
    }
}

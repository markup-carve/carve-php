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
     * @param array<string, mixed> $options
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, string>
     */
    public function take(array &$options): array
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
                || !is_string($class) || preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/D', $class) !== 1
            ) {
                throw new CarveOptionError('alignmentClasses', 'expected left, center or right mapped to one class name');
            }
            $out[strtolower($alignment)] = $class;
        }

        return $out;
    }
}

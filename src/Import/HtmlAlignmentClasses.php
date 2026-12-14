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
                !is_string($alignment) || !in_array($alignment, ['left', 'center', 'right'], true)
                || !is_string($class) || preg_match('/^[A-Za-z0-9_-]+$/D', $class) !== 1
            ) {
                throw new CarveOptionError('alignmentClasses', 'expected left, center or right mapped to one class name');
            }
            $out[$alignment] = $class;
        }

        $this->classes = $out;
    }

    /**
     * C2-M-121: map a supported effective alignment and retain other style declarations.
     *
     * @return array{className: string, restStyle: string|null, fromStyle: bool}|null
     */
    public function mapped(?string $style, ?string $align): ?array
    {
        if ($this->classes === []) {
            return null;
        }
        if ($style !== null && $this->hasComplexCss($style)) {
            return null;
        }
        [$effective, $hasAlignment, $rest] = $this->readStyle($style);
        $value = $hasAlignment ? $effective : strtolower($align ?? '');
        if ($value === null || !isset($this->classes[$value])) {
            return null;
        }

        return [
            'className' => $this->classes[$value],
            'restStyle' => $hasAlignment ? implode('; ', $rest) : null,
            'fromStyle' => $hasAlignment,
        ];
    }

    /**
     * @return array{string|null, bool, list<string>}
     */
    private function readStyle(?string $style): array
    {
        $parts = $style === null ? [] : explode(';', $style);
        $effective = null;
        $important = false;
        $hasAlignment = false;
        $rest = [];
        foreach ($parts as $part) {
            $text = trim($part);
            if ($text === '') {
                continue;
            }
            $pair = explode(':', $text, 2);
            $property = count($pair) === 2 ? strtolower(trim($pair[0])) : '';
            if ($property !== 'text-align') {
                $rest[] = $text;

                continue;
            }
            $hasAlignment = true;
            $value = trim($pair[1]);
            $priority = preg_match('/\s*!\s*important\s*$/iD', $value) === 1;
            $value = strtolower(trim(preg_replace('/\s*!\s*important\s*$/iD', '', $value) ?? $value));
            if (!$important || $priority) {
                $effective = $value;
                $important = $priority;
            }
        }

        return [$effective, $hasAlignment, $rest];
    }

    private function hasComplexCss(string $style): bool
    {
        return str_contains($style, '/*') || str_contains($style, '\\')
            || strpbrk($style, "\"'(){}[]") !== false;
    }
}

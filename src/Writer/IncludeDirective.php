<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Block\IncludeShape;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * An include directive as source text, from the fields of its node (C2-H-133, C2-H-171, C2-W-058).
 *
 * @internal
 */
final class IncludeDirective
{
    /**
     * The path, the section, the options in their table order, then the invalid options.
     *
     * @param array<mixed> $fields
     * @param array<string, string>|null $spelling C2-L-055: an option's source spelling, kept where it decodes to the value.
     */
    public function text(array $fields, ?array $spelling = null): string
    {
        $parts = [Shape::INCLUDE_OPEN, $this->path(PlainText::str($fields['path'] ?? ''))];
        $section = $fields['section'] ?? null;
        if (is_string($section)) {
            $parts[] = '#' . $section;
        }
        $options = is_array($fields['options'] ?? null) ? $fields['options'] : [];
        foreach (Tables::INCLUDE_OPTIONS as $spec) {
            $name = (string)$spec['name'];
            if (!array_key_exists($name, $options)) {
                continue;
            }
            $spelled = $spelling[$name] ?? null;
            $value = $options[$name];
            $parts[] = is_string($spelled) && $value !== true && $this->spells($name, $spelled, $value)
                ? '@' . $name . ':' . $spelled : $this->option($name, $value);
        }
        $invalidOptions = $fields['invalid'] ?? null;
        foreach (is_array($invalidOptions) ? $invalidOptions : [] as $invalid) {
            if (is_string($invalid)) {
                $parts[] = $invalid;
            }
        }
        // C2-B-237: alone in the directive, a bare `$name` reads as a snippet use.
        if (count($parts) === 2 && $parts[1][0] === '$' && Syntax::isName(substr($parts[1], 1))) {
            $parts[1] = '"' . $parts[1] . '"';
        }
        $parts[] = Shape::INCLUDE_CLOSE;

        return implode(' ', $parts);
    }

    /**
     * C2-W-058: one option as the tree holds it.
     */
    private function option(string $name, mixed $value): string
    {
        if ($value === true || ($value === '' && ($name === 'rows' || $name === 'cols'))) {
            return '@' . $name;
        }
        if (is_array($value)) {
            // C2-A-181: only a quoted `cols` value becomes a list, so a list is written quoted.
            $names = array_map(static fn (mixed $v): string => addcslashes(PlainText::str($v), '\\",'), $value);

            return '@' . $name . ':"' . implode(',', $names) . '"';
        }

        return '@' . $name . ':' . $this->value(PlainText::str($value), $name === 'cols');
    }

    /**
     * C2-L-055: whether `$spelled` reads back as the option value `$value`.
     */
    private function spells(string $name, string $spelled, mixed $value): bool
    {
        $line = Shape::INCLUDE_OPEN . ' x @' . $name . ':' . $spelled . ' ' . Shape::INCLUDE_CLOSE;
        $read = IncludeShape::parse($line, 0, strlen($line));

        return is_array($read['options'] ?? null) && array_key_exists($name, $read['options']) && $read['options'][$name] === $value;
    }

    /**
     * C2-B-202, C2-W-058: a tab may stand in a bare include path.
     */
    private function path(string $path): string
    {
        if ($path !== '' && strpbrk($path, ' #@}"') === false && !str_contains($path, "\u{201C}")) {
            return $path;
        }

        return '"' . addcslashes($path, '\\"') . '"';
    }

    /**
     * @param string $value
     * @param bool $stored A `cols` value that kept its quotes is written as stored.
     */
    private function value(string $value, bool $stored): string
    {
        if ($stored && strlen($value) >= 2 && $value[0] === Position::OUTPUT_QUOTE && str_ends_with($value, Position::OUTPUT_QUOTE)) {
            return $value;
        }
        if ($value === '' || strpbrk($value, Position::OPTION_CONTAINS) !== false || isset(Position::OPTION_FIRST[$value[0]])) {
            return Position::OUTPUT_QUOTE . $value . Position::OUTPUT_QUOTE;
        }

        return $value;
    }
}

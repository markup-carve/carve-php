<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;

/**
 * The source line of an include directive from its readonly node, which an unexpanded include writes in its place.
 *
 * @internal
 */
final class TypedIncludeText
{
    /**
     * HtmlRenderer::includeText(): the path, the section, the options in their order, then the invalid options.
     */
    public function text(IncludeNode $node): string
    {
        $parts = ['{{', $this->path($node->path)];
        if ($node->section !== null) {
            $parts[] = '#' . $node->section;
        }
        if ($node->options !== null) {
            array_push($parts, ...$this->options($node->options));
        }
        foreach ($node->invalid ?? [] as $invalid) {
            $parts[] = $invalid;
        }
        $parts[] = '}}';

        return implode(' ', $parts);
    }

    /**
     * C2-W-058: the options as the tree holds them, in the order of Tables::INCLUDE_OPTIONS.
     *
     * @return array<string>
     */
    private function options(IncludeNodeOptions $options): array
    {
        $out = [];
        if ($options->code !== null) {
            $out[] = $options->code === true ? '@code' : '@code:' . $this->value((string)$options->code, false);
        }
        foreach (['lines' => $options->lines, 'region' => $options->region] as $name => $value) {
            if ($value !== null) {
                $out[] = '@' . $name . ':' . $this->value($value, false);
            }
        }
        if ($options->rows !== null) {
            $out[] = $options->rows === '' ? '@rows' : '@rows:' . $this->value($options->rows, false);
        }
        if ($options->cols !== null) {
            $out[] = $this->cols($options->cols);
        }
        if ($options->shift !== null) {
            $out[] = '@shift:' . $this->value((string)$options->shift, false);
        }

        return $out;
    }

    /**
     * C2-A-181: only a quoted `cols` value becomes a list, so a list is written quoted.
     *
     * @param array<string>|string $cols
     */
    private function cols(array|string $cols): string
    {
        if (is_array($cols)) {
            return '@cols:"' . implode(',', array_map(static fn (string $name): string => addcslashes($name, '\\",'), $cols)) . '"';
        }

        return $cols === '' ? '@cols' : '@cols:' . $this->value($cols, true);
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
        if ($stored && strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
            return $value;
        }
        if ($value === '' || strpbrk($value, " \t@}") !== false || $value[0] === '"' || $value[0] === "'") {
            return '"' . $value . '"';
        }

        return $value;
    }

    /**
     * Expander::shownPath(): the path a message about the include shows.
     */
    public function shownPath(IncludeNode $node): string
    {
        return str_starts_with($node->path, '/') ? '[absolute path]'
            : (preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $node->path) === 1 ? '[URI]' : $node->path);
    }
}

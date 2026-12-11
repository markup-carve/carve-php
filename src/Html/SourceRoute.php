<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Keeps a source that combines table continuation and inline footnotes on the readonly route until the two renderers
 * agree on it. Other default source can use the internal source renderer without constructing readonly nodes.
 *
 * @internal
 */
final class SourceRoute
{
    /**
     * The implicit file resolver changes nothing until an include opener appears.
     *
     * @param string $source
     * @param list<string> $optionNames
     * @param bool $explicitIncludes
     * @param string $file
     * @param bool $explicitRoot
     */
    public function cliAllowed(string $source, array $optionNames, bool $explicitIncludes, string $file, bool $explicitRoot): bool
    {
        return !$explicitIncludes && ($optionNames === [] || $optionNames === ['includes'])
            && ($optionNames !== ['includes'] || !str_contains($source, '{{') || !$this->resolvedInclude($source, $file, $explicitRoot))
            && (!str_contains($source, '+') || $this->internal($source));
    }

    private function resolvedInclude(string $source, string $file, bool $explicitRoot): bool
    {
        if ($explicitRoot) {
            return true;
        }
        $count = preg_match_all('~\{\{[ \t]+([A-Za-z0-9._/-]+)(?=[ \t#@])[^}\n]*\}\}~', $source, $matches);
        if ($count === false || $count !== substr_count($source, '{{')) {
            return true;
        }
        foreach ($matches[1] as $path) {
            if (str_starts_with($path, '/') || file_exists(dirname($file) . '/' . $path)) {
                return true;
            }
        }

        return false;
    }

    public function cliPlain(string $source, bool $strict): ?string
    {
        if (str_contains($source, '{{') && str_contains($source, '}}')) {
            return null;
        }
        if (($source[0] ?? '') === '|' && $strict) {
            return CoreLayout::render($source) ?? (new SmallSource())->render($source, true);
        }
        if (!$strict && !str_contains($source, '^') && !str_contains($source, '<')) {
            $core = CoreLayout::render($source);
            if ($core !== null) {
                return $core;
            }
        }

        return (new SmallSource())->render($source, $strict);
    }

    public function internal(string $source): bool
    {
        if (!str_contains($source, '^[')) {
            return true;
        }
        foreach (preg_split('/\r?\n[ \t]*\r?\n/', $source) ?: [] as $block) {
            if (str_contains($block, '^[') && preg_match('/(?m)^[ \t]*(?:(?:>|[-*])[ \t]+)*\+/', $block) === 1) {
                return false;
            }
        }

        return true;
    }
}

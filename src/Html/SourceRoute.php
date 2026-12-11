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
     */
    public function cliAllowed(string $source, array $optionNames, bool $explicitIncludes): bool
    {
        return !$explicitIncludes && ($optionNames === [] || $optionNames === ['includes'])
            && (!str_contains($source, '+') || $this->internal($source));
    }

    public function cliPlain(string $source, bool $strict): ?string
    {
        if (str_contains($source, '{{') && str_contains($source, '}}')) {
            return null;
        }
        if (($source[0] ?? '') === '|') {
            $table = CoreLayout::render($source);
            if ($table !== null) {
                return $table;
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

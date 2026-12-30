<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The script element that hands a JSON configuration to a client library.
 *
 * @internal
 */
final class JsonScript
{
    /**
     * `</` would end the element early, and `<!--` before `<script` keeps `</script>` from ending it; both become JSON escapes.
     */
    public static function element(string $json): string
    {
        return '<script type="application/json">' . str_replace(['</', '<!--'], ['<\\/', '<\\u0021--'], $json) . '</script>';
    }
}

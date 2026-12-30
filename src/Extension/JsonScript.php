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
     *
     * @var array<string, string>
     */
    public const ESCAPES = ['</' => '<\\/', '<!--' => '<\\u0021--'];
}

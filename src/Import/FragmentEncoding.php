<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * An id as a destination writes it: printable non-ASCII stays, the rest is percent-encoded as in carve-js.
 *
 * @internal
 */
final class FragmentEncoding
{
    public function of(string $id): string
    {
        if (preg_match('/[^A-Za-z0-9_-]/', $id) !== 1) {
            return $id;
        }
        preg_match_all('/[^A-Za-z0-9\-_.!~*\'()\x{80}-\x{10FFFF}]|[\p{Z}\p{Cc}]/u', $id, $matches);

        return strtr($id, array_combine($matches[0], array_map(rawurlencode(...), $matches[0])));
    }
}

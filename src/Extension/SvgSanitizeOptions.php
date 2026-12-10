<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Generated\Option\UrlPolicy;

/**
 * Options for `SvgSanitizer::sanitize()`, the same as carve-js `SanitizeSvgOptions`. Every flag defaults to off.
 */
final readonly class SvgSanitizeOptions
{
    /**
     * @param bool $allowStyle Keep the `style` attribute when its value cannot fetch or execute. The `<style>` element
     *   is always dropped.
     * @param bool $allowLinks Keep `<a>` and its external `href` (safe schemes only).
     * @param bool $allowAnimation Keep the SMIL elements `animate`, `animateTransform`, `animateMotion`, `set` and
     *   `mpath`.
     * @param bool $allowExternalImages Keep `<image>` and its external `href` (safe schemes only; `data:` stays
     *   refused).
     * @param \MarkupCarve\Carve\Generated\Option\UrlPolicy|null $urlPolicy The scheme policy of C2-H-128; null is
     *   the default deny list.
     */
    public function __construct(
        public bool $allowStyle = false,
        public bool $allowLinks = false,
        public bool $allowAnimation = false,
        public bool $allowExternalImages = false,
        public ?UrlPolicy $urlPolicy = null,
    ) {
    }
}

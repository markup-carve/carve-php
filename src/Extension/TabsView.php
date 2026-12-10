<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * C2-X-043: the `carve.tabs` markup: radio inputs (`css`), a WAI-ARIA tablist (`aria`), or the build-time sections.
 *
 * @internal
 */
enum TabsView
{
    case Css;
    case Aria;
    case Static;
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * A standard renderer that needs more of the engine than the public `RenderHost` offers.
 *
 * @internal
 */
interface NeedsHostServices extends NodeRenderer
{
    public function withServices(HostServices $services): NodeRenderer;
}

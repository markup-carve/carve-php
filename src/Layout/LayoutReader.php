<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * Reads a source-layout sidecar from its JSON (C2-L-058) for `write()`, `format()` and their diagnostics forms, which
 * check it again against the tree they write.
 */
final class LayoutReader
{
    /**
     * A record the layout schema or C2-L-008 refuses throws `CarveLayoutError`.
     */
    public function fromJson(string $json): Layout
    {
        return (new SidecarReader())->json($json);
    }
}

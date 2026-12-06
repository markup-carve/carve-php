<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use Closure;
use MarkupCarve\Carve\Json\TypedNodeMap;

/**
 * The current target's core fallback writer for a registered extension.
 */
final class ExportHost
{
    /**
     * @param string $target
     * @param \Closure(): string $fallback
     * @param array<string, string> $texts The source texts by file, for the positions of readonly nodes.
     */
    public function __construct(
        public readonly string $target,
        private readonly Closure $fallback,
        private readonly array $texts = [],
    ) {
    }

    /**
     * @internal The map an exporter that takes readonly nodes reads its node through.
     */
    public function typedMap(): TypedNodeMap
    {
        return new TypedNodeMap($this->texts);
    }

    public function fallback(): string
    {
        return ($this->fallback)();
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\ResolverBridge;
use MarkupCarve\Carve\Options as LegacyOptions;

/**
 * Include resolver and limits; the legacy validator preserves the normative refusal paths.
 *
 */
final readonly class Includes
{
    /**
     * @param \MarkupCarve\Carve\Include\IncludeResolver|\Closure $resolver A closure takes an `IncludeRequest` and returns an
     *   `IncludeResponse`, as `IncludeResolver::resolve()`.
     * @param string|null $file
     * @param int|null $depth
     * @param int|null $bytes
     * @param int|null $maxDiagnostics
     */
    public function __construct(
        public IncludeResolver|Closure $resolver,
        public ?string $file = null,
        public ?int $depth = null,
        public ?int $bytes = null,
        public ?int $maxDiagnostics = null,
    ) {
        LegacyOptions::from(['includes' => $this->toArray()]);
    }

    /** @return array{resolver: Closure, file?: string|null, depth?: int, bytes?: int, maxDiagnostics?: int} */
    public function toArray(): array
    {
        $out = ['resolver' => (new ResolverBridge())->arrayClosure($this->resolver)];
        if ($this->file !== null) {
            $out['file'] = $this->file;
        }
        if ($this->depth !== null) {
            $out['depth'] = $this->depth;
        }
        if ($this->bytes !== null) {
            $out['bytes'] = $this->bytes;
        }
        if ($this->maxDiagnostics !== null) {
            $out['maxDiagnostics'] = $this->maxDiagnostics;
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Options as LegacyOptions;

/**
 * Include resolver and limits; the legacy validator preserves the normative refusal paths.
 *
 * @internal
 */
final readonly class Includes
{
    public function __construct(
        public Closure $resolver,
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
        $out = ['resolver' => $this->resolver];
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

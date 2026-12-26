<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

use Closure;
use MarkupCarve\Carve\EngineOptions as LegacyOptions;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Include\IncludeResolver;

/**
 * Include resolver and limits; the legacy validator preserves the normative refusal paths.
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
     * @param int|null $count How many includes one expansion tests, refused ones too (C2-N-067).
     */
    public function __construct(
        public IncludeResolver|Closure $resolver,
        public ?string $file = null,
        public ?int $depth = null,
        public ?int $bytes = null,
        public ?int $maxDiagnostics = null,
        public ?int $count = null,
    ) {
        LegacyOptions::from(['includes' => (new OptionArrays())->includes($this)]);
    }
}

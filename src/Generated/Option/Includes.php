<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use Closure;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Include\IncludeResolver;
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
        LegacyOptions::from(['includes' => (new OptionArrays())->includes($this)]);
    }
}

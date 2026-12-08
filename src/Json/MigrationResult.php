<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Layout\Layout;

/**
 * A stored tree migrated to the current shape (C2-A-176 to C2-A-180). `envelope` is the 3.0 envelope as JSON text,
 * set when the input was an envelope; it keeps the input's vocabulary and extension declarations.
 */
final readonly class MigrationResult
{
    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout $layout The source-layout record (C2-L-046).
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics The `migration-loss` entries.
     * @param string|null $envelope
     */
    public function __construct(
        public Document $tree,
        public Layout $layout,
        public array $diagnostics,
        public ?string $envelope = null,
    ) {
    }
}

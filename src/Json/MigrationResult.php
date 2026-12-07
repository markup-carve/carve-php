<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * A stored tree migrated to the current shape (C2-A-176 to C2-A-180). `document` is the tree as decoded JSON; pass
 * `json_encode($result->document)` to `Carve::decodeTree()`. `envelope` is set when the input was an envelope.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final readonly class MigrationResult
{
    /**
     * @param array<array-key, Json> $document
     * @param array<array-key, Json> $layout The source-layout record (C2-L-046).
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics The `migration-loss` entries.
     * @param array<array-key, Json>|null $envelope
     */
    public function __construct(
        public array $document,
        public array $layout,
        public array $diagnostics,
        public ?array $envelope = null,
    ) {
    }
}

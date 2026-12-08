<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Json\TreeMigration;

/**
 * The migration result as decoded JSON, in the key order the migration writes, for tests that read paths or compare
 * with the input arrays. `Carve::migrateTree()` gives the same result as typed records.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final readonly class MigrationArrays
{
    /**
     * @param array<array-key, Json> $document
     * @param array<array-key, Json> $layout
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param array<array-key, Json>|null $envelope
     */
    private function __construct(
        public array $document,
        public array $layout,
        public array $diagnostics,
        public ?array $envelope,
    ) {
    }

    public static function of(string $json, ?string $source = null): self
    {
        $result = (new TreeMigration())->arrays($json, $source === null ? [] : ['source' => $source]);

        return new self($result['document'], $result['layout'], $result['diagnostics'], $result['envelope']);
    }
}

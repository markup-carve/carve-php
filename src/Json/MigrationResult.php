<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticsJson;
use MarkupCarve\Carve\Layout\Layout;
use stdClass;

/**
 * A stored tree migrated to the current shape (C2-A-176 to C2-A-180). `envelope` is the 3.0 envelope as JSON text,
 * set when the input was an envelope; it keeps the input's vocabulary and extension declarations.
 *
 * @phpstan-import-type DiagnosticJson from \MarkupCarve\Carve\Diagnostics\Diagnostic
 */
final readonly class MigrationResult implements JsonSerializable
{
    use DiagnosticsJson;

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

    /**
     * @return array<string>
     */
    public function codes(): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code, $this->diagnostics);
    }

    /**
     * The JSON shape of the result (C2-T-005): `tree` as `Carve::encodeTree()` gives it, `envelope` as decoded JSON.
     *
     * @return array{
     *   tree: \stdClass,
     *   layout: \MarkupCarve\Carve\Layout\Layout,
     *   diagnostics: array<DiagnosticJson>,
     *   envelope?: \stdClass,
     * }
     */
    public function jsonSerialize(): array
    {
        $out = ['tree' => (new TreeJsonValue())->of($this->tree), 'layout' => $this->layout, 'diagnostics' => $this->diagnosticsJson()];
        $envelope = $this->envelope === null ? null : json_decode($this->envelope, false, 100000, JSON_THROW_ON_ERROR);
        if ($envelope instanceof stdClass) {
            $out['envelope'] = $envelope;
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Export\ExportResult;
use RuntimeException;

/**
 * The engine exports a test compared the typed export against, recorded as the JSON of their `ExportResult` (#6658,
 * maintainer ruling 2026-12-09). Loops over the corpus store its SHA-256 instead.
 */
trait EngineExportOracle
{
    use EngineOracleOutputs;

    /**
     * @throws \RuntimeException
     *
     * @return array{output: string, diagnostics: array<mixed>, suppressedDiagnostics: int}
     */
    private function engineExport(?string $label = null): array
    {
        $value = $this->engineOutput($label);
        if (!is_array($value) || !is_string($value['output'] ?? null)) {
            throw new RuntimeException('Not a recorded export: ' . ($label ?? ''));
        }

        /** @var array{output: string, diagnostics: array<mixed>, suppressedDiagnostics: int} */
        return $value;
    }

    private function assertEngineExport(ExportResult $typed, ?string $label = null, string $message = ''): void
    {
        self::assertSame($this->engineExport($label), self::exportJson($typed), $message);
    }

    /**
     * Whether a digest was recorded for the corpus input, which the export then matches; an input added after the
     * recording has none.
     */
    private function assertEngineExportDigest(ExportResult $typed, string $label): bool
    {
        if (!$this->hasEngineOutput($label)) {
            return false;
        }
        self::assertSame($this->engineOutput($label), self::engineDigest(self::exportJson($typed)), $label);

        return true;
    }

    /**
     * @return array{output: string, diagnostics: array<mixed>, suppressedDiagnostics: int}
     */
    private static function exportJson(ExportResult $result): array
    {
        /** @var array{output: string, diagnostics: array<mixed>, suppressedDiagnostics: int} */
        return json_decode(json_encode($result, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}

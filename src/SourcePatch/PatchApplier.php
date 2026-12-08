<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use MarkupCarve\Carve\Json\TreePatch;

/**
 * C2-T-068: check a version 2 patch against its source, then apply every edit or none.
 *
 * @internal
 */
final class PatchApplier
{
    /**
     * @var string
     */
    private const FINGERPRINT = '/^sha256:[0-9a-f]{64}$/';

    public function __construct(private readonly Utf8Units $units = new Utf8Units())
    {
    }

    public function apply(string $source, SourcePatch $patch): string
    {
        $this->checkPatch($patch, $source);
        $this->checkEdits($patch, $source);
        $out = '';
        $cursor = 0;
        foreach ($patch->edits as $edit) {
            $out .= substr($source, $cursor, $edit->startByte - $cursor) . $edit->replacement;
            $cursor = $edit->endByte;
        }

        return $out . substr($source, $cursor);
    }

    /**
     * @throws \MarkupCarve\Carve\SourcePatch\CarveSourcePatchError
     */
    private function checkPatch(SourcePatch $patch, string $source): void
    {
        if ($patch->version !== 2) {
            throw new CarveSourcePatchError('/version', SourcePatchErrorReason::UnsupportedVersion, 'unsupported source patch version');
        }
        if ($patch->sourceBytes < 0) {
            throw new CarveSourcePatchError('/sourceBytes', SourcePatchErrorReason::InvalidPatch, 'invalid byte count');
        }
        if ($patch->sourceBytes !== strlen($source)) {
            throw new CarveSourcePatchError('', SourcePatchErrorReason::StaleSource, 'stale source byte count');
        }
        if (!preg_match(self::FINGERPRINT, $patch->sourceFingerprint)) {
            throw new CarveSourcePatchError('/sourceFingerprint', SourcePatchErrorReason::InvalidFingerprint, 'invalid fingerprint');
        }
        if ($patch->sourceFingerprint !== TreePatch::fingerprint($source)) {
            throw new CarveSourcePatchError('', SourcePatchErrorReason::StaleSource, 'stale source fingerprint');
        }
        if (!preg_match(self::FINGERPRINT, $patch->targetTreeFingerprint)) {
            throw new CarveSourcePatchError('/targetTreeFingerprint', SourcePatchErrorReason::InvalidFingerprint, 'invalid fingerprint');
        }
    }

    /**
     * @throws \MarkupCarve\Carve\SourcePatch\CarveSourcePatchError
     */
    private function checkEdits(SourcePatch $patch, string $source): void
    {
        $allowed = $this->units->boundaries($source);
        $length = strlen($source);
        $end = 0;
        $insertion = false;
        foreach (array_values($patch->edits) as $index => $edit) {
            $path = '/edits/' . $index;
            $this->checkEdit($edit, $path, $length, $allowed);
            if ($edit->startByte < $end) {
                throw new CarveSourcePatchError(
                    $path . '/startByte',
                    SourcePatchErrorReason::OutOfOrderOrOverlap,
                    'edits overlap or are out of order',
                );
            }
            if ($insertion && $edit->startByte === $end && $edit->startByte === $edit->endByte) {
                throw new CarveSourcePatchError(
                    $path . '/startByte',
                    SourcePatchErrorReason::AmbiguousInsertion,
                    'ambiguous insertion order',
                );
            }
            $end = $edit->endByte;
            $insertion = $edit->startByte === $edit->endByte;
        }
    }

    /**
     * @throws \MarkupCarve\Carve\SourcePatch\CarveSourcePatchError
     */
    private function checkEdit(SourceEdit $edit, string $path, int $length, string $allowed): void
    {
        if ($edit->startByte < 0) {
            throw new CarveSourcePatchError($path . '/startByte', SourcePatchErrorReason::OutOfBounds, 'invalid start');
        }
        if ($edit->endByte < $edit->startByte || $edit->endByte > $length) {
            throw new CarveSourcePatchError($path . '/endByte', SourcePatchErrorReason::OutOfBounds, 'invalid end');
        }
        if (!mb_check_encoding($edit->replacement, 'UTF-8')) {
            throw new CarveSourcePatchError($path . '/replacement', SourcePatchErrorReason::InvalidPatch, 'invalid UTF-8 replacement');
        }
        if (!$this->units->allowed($allowed, $edit->startByte)) {
            throw new CarveSourcePatchError($path . '/startByte', SourcePatchErrorReason::InvalidUtf8Boundary, 'invalid UTF-8 boundary');
        }
        if (!$this->units->allowed($allowed, $edit->endByte)) {
            throw new CarveSourcePatchError($path . '/endByte', SourcePatchErrorReason::InvalidUtf8Boundary, 'invalid UTF-8 boundary');
        }
    }
}

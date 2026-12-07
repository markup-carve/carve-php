<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use stdClass;

/**
 * Reads a version 2 source patch from its decoded JSON, as `json_decode($json, true)` gives it (C2-T-068).
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final class SourcePatchReader
{
    /**
     * @var array<string>
     */
    private const FIELDS = ['version', 'sourceFingerprint', 'sourceBytes', 'targetTreeFingerprint', 'edits'];

    /**
     * @var array<string>
     */
    private const EDIT_FIELDS = ['startByte', 'endByte', 'replacement'];

    /**
     * @param array<array-key, Json> $data
     *
     * @throws \MarkupCarve\Carve\SourcePatch\SourcePatchError
     */
    public function read(array $data): SourcePatch
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::FIELDS, true)) {
                throw new SourcePatchError('/' . $key, 'unknown patch field');
            }
        }
        $edits = $data['edits'] ?? null;
        if (!is_array($edits) || !array_is_list($edits)) {
            throw new SourcePatchError('/edits', 'edits must be a list');
        }

        return new SourcePatch(
            $this->integer($data['version'] ?? null, '/version', 'unsupported source patch version'),
            $this->text($data['sourceFingerprint'] ?? null, '/sourceFingerprint', 'invalid fingerprint'),
            $this->integer($data['sourceBytes'] ?? null, '/sourceBytes', 'invalid byte count'),
            $this->text($data['targetTreeFingerprint'] ?? null, '/targetTreeFingerprint', 'invalid fingerprint'),
            array_map($this->edit(...), $edits, array_keys($edits)),
        );
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $edit
     * @param int $index
     *
     * @throws \MarkupCarve\Carve\SourcePatch\SourcePatchError
     */
    private function edit(stdClass|array|string|float|int|bool|null $edit, int $index): SourceEdit
    {
        $path = '/edits/' . $index;
        if (!is_array($edit) || ($edit !== [] && array_is_list($edit))) {
            throw new SourcePatchError($path, 'edit must be an object');
        }
        foreach (array_keys($edit) as $key) {
            if (!in_array($key, self::EDIT_FIELDS, true)) {
                throw new SourcePatchError($path . '/' . $key, 'unknown edit field');
            }
        }

        return new SourceEdit(
            $this->integer($edit['startByte'] ?? null, $path . '/startByte', 'invalid start'),
            $this->integer($edit['endByte'] ?? null, $path . '/endByte', 'invalid end'),
            $this->text($edit['replacement'] ?? null, $path . '/replacement', 'invalid UTF-8 replacement'),
        );
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param string $path
     * @param string $reason
     *
     * @throws \MarkupCarve\Carve\SourcePatch\SourcePatchError
     */
    private function integer(stdClass|array|string|float|int|bool|null $value, string $path, string $reason): int
    {
        if (!is_int($value)) {
            throw new SourcePatchError($path, $reason);
        }

        return $value;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param string $path
     * @param string $reason
     *
     * @throws \MarkupCarve\Carve\SourcePatch\SourcePatchError
     */
    private function text(stdClass|array|string|float|int|bool|null $value, string $path, string $reason): string
    {
        if (!is_string($value)) {
            throw new SourcePatchError($path, $reason);
        }

        return $value;
    }
}

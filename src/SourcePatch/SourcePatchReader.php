<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonException;
use MarkupCarve\Carve\Merge\JsonValue;
use stdClass;

/**
 * Reads a version 2 source patch from its JSON, as `json_encode()` of a `SourcePatch` gives it (C2-T-068).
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
    private const EDIT_FIELDS = ['startOffset', 'endOffset', 'replacement'];

    /**
     * @throws \MarkupCarve\Carve\SourcePatch\CarveSourcePatchError For text that is no JSON object or no valid patch.
     */
    public function fromJson(string $json): SourcePatch
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CarveSourcePatchError('', SourcePatchErrorReason::InvalidPatch, 'invalid JSON');
        }
        // Decoded to arrays, `{}` and `[]` look alike: the leading brace tells them apart.
        if (!(new JsonValue())->isJson($data) || !is_array($data) || preg_match('/^\s*\{/', $json) !== 1) {
            throw new CarveSourcePatchError('', SourcePatchErrorReason::InvalidPatch, 'patch must be an object');
        }

        return $this->read($data);
    }

    /**
     * @param array<array-key, Json> $data
     *
     * @throws \MarkupCarve\Carve\SourcePatch\CarveSourcePatchError
     */
    private function read(array $data): SourcePatch
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::FIELDS, true)) {
                throw new CarveSourcePatchError('/' . $key, SourcePatchErrorReason::InvalidPatch, 'unknown patch field');
            }
        }
        $edits = $data['edits'] ?? null;
        if (!is_array($edits) || !array_is_list($edits)) {
            throw new CarveSourcePatchError('/edits', SourcePatchErrorReason::InvalidPatch, 'edits must be a list');
        }

        return new SourcePatch(
            $this->integer(
                $data['version'] ?? null,
                '/version',
                SourcePatchErrorReason::UnsupportedVersion,
                'unsupported source patch version',
            ),
            $this->text(
                $data['sourceFingerprint'] ?? null,
                '/sourceFingerprint',
                SourcePatchErrorReason::InvalidFingerprint,
                'invalid fingerprint',
            ),
            $this->integer(
                $data['sourceBytes'] ?? null,
                '/sourceBytes',
                SourcePatchErrorReason::InvalidPatch,
                'invalid byte count',
            ),
            $this->text(
                $data['targetTreeFingerprint'] ?? null,
                '/targetTreeFingerprint',
                SourcePatchErrorReason::InvalidFingerprint,
                'invalid fingerprint',
            ),
            array_map($this->edit(...), $edits, array_keys($edits)),
        );
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $edit
     * @param int $index
     *
     * @throws \MarkupCarve\Carve\SourcePatch\CarveSourcePatchError
     */
    private function edit(stdClass|array|string|float|int|bool|null $edit, int $index): SourceEdit
    {
        $path = '/edits/' . $index;
        if (!is_array($edit) || ($edit !== [] && array_is_list($edit))) {
            throw new CarveSourcePatchError($path, SourcePatchErrorReason::InvalidPatch, 'edit must be an object');
        }
        foreach (array_keys($edit) as $key) {
            if (!in_array($key, self::EDIT_FIELDS, true)) {
                throw new CarveSourcePatchError($path . '/' . $key, SourcePatchErrorReason::InvalidPatch, 'unknown edit field');
            }
        }

        return new SourceEdit(
            $this->integer(
                $edit['startOffset'] ?? null,
                $path . '/startOffset',
                SourcePatchErrorReason::OutOfBounds,
                'invalid start',
            ),
            $this->integer($edit['endOffset'] ?? null, $path . '/endOffset', SourcePatchErrorReason::OutOfBounds, 'invalid end'),
            $this->text(
                $edit['replacement'] ?? null,
                $path . '/replacement',
                SourcePatchErrorReason::InvalidPatch,
                'invalid UTF-8 replacement',
            ),
        );
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param string $path
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatchErrorReason $reason
     * @param string $detail
     *
     * @throws \MarkupCarve\Carve\SourcePatch\CarveSourcePatchError
     */
    private function integer(
        stdClass|array|string|float|int|bool|null $value,
        string $path,
        SourcePatchErrorReason $reason,
        string $detail,
    ): int {
        if (!is_int($value)) {
            throw new CarveSourcePatchError($path, $reason, $detail);
        }

        return $value;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param string $path
     * @param \MarkupCarve\Carve\SourcePatch\SourcePatchErrorReason $reason
     * @param string $detail
     *
     * @throws \MarkupCarve\Carve\SourcePatch\CarveSourcePatchError
     */
    private function text(
        stdClass|array|string|float|int|bool|null $value,
        string $path,
        SourcePatchErrorReason $reason,
        string $detail,
    ): string {
        if (!is_string($value)) {
            throw new CarveSourcePatchError($path, $reason, $detail);
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

use JsonSerializable;

/**
 * A version 2 source patch (C2-T-066, C2-T-068): SHA-256 fingerprints of the source and target tree, and ordered
 * UTF-8 byte edits.
 */
final class SourcePatch implements JsonSerializable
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
     * @param int $version
     * @param string $sourceFingerprint
     * @param int $sourceBytes
     * @param string $targetTreeFingerprint
     * @param array<\MarkupCarve\Carve\SourcePatch\SourceEdit> $edits
     */
    public function __construct(
        public readonly int $version,
        public readonly string $sourceFingerprint,
        public readonly int $sourceBytes,
        public readonly string $targetTreeFingerprint,
        public readonly array $edits,
    ) {
    }

    /**
     * Reads the decoded JSON of a patch, as `json_decode($json, true)` gives it.
     *
     * @param array<string, mixed> $data
     *
     * @throws \MarkupCarve\Carve\SourcePatch\SourcePatchError
     */
    public static function fromArray(array $data): self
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

        return new self(
            self::integer($data['version'] ?? null, '/version', 'unsupported source patch version'),
            self::text($data['sourceFingerprint'] ?? null, '/sourceFingerprint', 'invalid fingerprint'),
            self::integer($data['sourceBytes'] ?? null, '/sourceBytes', 'invalid byte count'),
            self::text($data['targetTreeFingerprint'] ?? null, '/targetTreeFingerprint', 'invalid fingerprint'),
            array_map(self::edit(...), $edits, array_keys($edits)),
        );
    }

    /**
     * @throws \MarkupCarve\Carve\SourcePatch\SourcePatchError
     */
    private static function edit(mixed $edit, int $index): SourceEdit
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
            self::integer($edit['startByte'] ?? null, $path . '/startByte', 'invalid start'),
            self::integer($edit['endByte'] ?? null, $path . '/endByte', 'invalid end'),
            self::text($edit['replacement'] ?? null, $path . '/replacement', 'invalid UTF-8 replacement'),
        );
    }

    /**
     * @throws \MarkupCarve\Carve\SourcePatch\SourcePatchError
     */
    private static function integer(mixed $value, string $path, string $reason): int
    {
        if (!is_int($value)) {
            throw new SourcePatchError($path, $reason);
        }

        return $value;
    }

    /**
     * @throws \MarkupCarve\Carve\SourcePatch\SourcePatchError
     */
    private static function text(mixed $value, string $path, string $reason): string
    {
        if (!is_string($value)) {
            throw new SourcePatchError($path, $reason);
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'version' => $this->version,
            'sourceFingerprint' => $this->sourceFingerprint,
            'sourceBytes' => $this->sourceBytes,
            'targetTreeFingerprint' => $this->targetTreeFingerprint,
            'edits' => $this->edits,
        ];
    }
}

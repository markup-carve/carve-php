<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use JsonException;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Json\CarvePatchError;
use MarkupCarve\Carve\Json\PatchEntryReader;
use MarkupCarve\Carve\Json\PatchOperation;
use MarkupCarve\Carve\Json\PatchOperationCheck;
use MarkupCarve\Carve\Merge\JsonValue;
use stdClass;

/**
 * Reads a reversible tree patch back from its serialized form or from the members of `toArray()`.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final class ReversibleTreePatchReader
{
    private readonly JsonValue $json;

    public function __construct()
    {
        $this->json = new JsonValue();
    }

    /**
     * The direction a caller names as text, refused as the `direction` argument when it is neither (C2-T-071).
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    public function direction(string $direction): PatchDirection
    {
        return PatchDirection::tryFrom($direction)
            ?? throw new CarveOptionError('direction', json_encode($direction) . ' is neither forward nor inverse');
    }

    /**
     * Reads a serialized patch, as `json_encode()` of a patch gives it.
     *
     * @param string $json
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     *
     * @return \MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatch
     */
    public function fromJson(string $json): ReversibleTreePatch
    {
        try {
            $data = json_decode($json, false, 100000, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CarveReversiblePatchError('', ReversiblePatchReason::InvalidPatch);
        }
        if (!$data instanceof stdClass) {
            throw new CarveReversiblePatchError('', ReversiblePatchReason::InvalidPatch);
        }

        return $this->fromArray($this->json->members($data));
    }

    /**
     * Reads a patch held as an array with the members of `toArray()`, whose operations may be `PatchOperation`
     * objects or decoded entries.
     *
     * @param array<array-key, Json|array<\MarkupCarve\Carve\Json\PatchOperation>> $data
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     *
     * @return \MarkupCarve\Carve\ReversiblePatch\ReversibleTreePatch
     */
    public function fromArray(array $data): ReversibleTreePatch
    {
        if ($data !== [] && array_is_list($data)) {
            throw new CarveReversiblePatchError('', ReversiblePatchReason::InvalidPatch);
        }
        $version = $data['version'] ?? null;
        if (is_float($version) && is_finite($version) && floor($version) === $version && abs($version) < 2 ** 53) {
            $version = (int)$version;
        }
        if (!is_int($version)) {
            throw new CarveReversiblePatchError('/version', ReversiblePatchReason::InvalidPatch);
        }
        if ($version !== ReversibleTreePatch::VERSION) {
            throw new CarveReversiblePatchError('/version', ReversiblePatchReason::UnsupportedVersion);
        }
        $before = $this->fingerprint($data, 'beforeFingerprint');
        $after = $this->fingerprint($data, 'afterFingerprint');

        return new ReversibleTreePatch($this->operations($data, 'forward'), $this->operations($data, 'inverse'), $before, $after);
    }

    /**
     * @param array<array-key, Json|array<\MarkupCarve\Carve\Json\PatchOperation>> $data
     * @param string $field
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     */
    private function fingerprint(array $data, string $field): string
    {
        $value = $data[$field] ?? null;
        if (!is_string($value) || preg_match(ReversibleTreePatch::FINGERPRINT, $value) !== 1) {
            throw new CarveReversiblePatchError('/' . $field, ReversiblePatchReason::InvalidPatch);
        }

        return $value;
    }

    /**
     * @param array<array-key, Json|array<\MarkupCarve\Carve\Json\PatchOperation>> $data
     * @param string $field
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     *
     * @return array<\MarkupCarve\Carve\Json\PatchOperation>
     */
    private function operations(array $data, string $field): array
    {
        $value = $data[$field] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            throw new CarveReversiblePatchError('/' . $field, ReversiblePatchReason::InvalidPatch);
        }
        $operations = [];
        foreach ($value as $index => $operation) {
            $operations[] = $operation instanceof PatchOperation
                ? $operation
                : $this->operation($operation, '/' . $field . '/' . $index . '/');
        }

        return $operations;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $operation
     * @param string $at
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     */
    private function operation(stdClass|array|string|float|int|bool|null $operation, string $at): PatchOperation
    {
        if (is_array($operation) && ($operation === [] || !array_is_list($operation))) {
            $operation = (object)$operation;
        }
        $field = (new PatchOperationCheck())->malformedField($operation);
        if ($field !== null) {
            throw new CarveReversiblePatchError($at . $field, ReversiblePatchReason::InvalidPatch);
        }
        try {
            return (new PatchEntryReader())->operation($operation, rtrim($at, '/'));
        } catch (CarvePatchError $e) {
            throw new CarveReversiblePatchError($e->path, ReversiblePatchReason::InvalidPatch);
        }
    }
}

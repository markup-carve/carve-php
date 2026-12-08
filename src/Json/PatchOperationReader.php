<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;
use MarkupCarve\Carve\Merge\JsonValue;
use stdClass;

/**
 * Reads stored JSON Patch text (RFC 6902) into operations, as `json_encode()` of `diffTree()` writes it.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final class PatchOperationReader
{
    /**
     * A JSON list of operations.
     *
     * @return array<\MarkupCarve\Carve\Json\PatchOperation>
     */
    public function fromJson(string $json): array
    {
        return (new PatchEntryReader())->operations($this->decode($json));
    }

    /**
     * One operation.
     */
    public function operationFromJson(string $json): PatchOperation
    {
        return (new PatchEntryReader())->operation($this->decode($json), '');
    }

    /**
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function decode(string $json): stdClass|array|string|float|int|bool|null
    {
        try {
            return (new JsonValue())->decode($json);
        } catch (JsonException) {
            throw new CarvePatchError('', PatchErrorReason::InvalidPatch, 'not JSON');
        }
    }
}

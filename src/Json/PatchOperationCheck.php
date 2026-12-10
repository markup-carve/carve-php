<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use stdClass;
use function array_key_exists;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;

/**
 * Checks one serialized RFC 6902 operation before any replay.
 *
 * @internal
 */
final class PatchOperationCheck
{
    /**
     * The field that makes the operation invalid: `op`, `path`, `value`, `from`, or null.
     */
    public function malformedField(mixed $operation): ?string
    {
        if ($operation instanceof stdClass) {
            $operation = get_object_vars($operation);
        }
        if (!is_array($operation) || ($operation !== [] && array_is_list($operation))) {
            return 'op';
        }
        $path = $operation['path'] ?? null;
        if (!is_string($path) || !(new PatchEntryReader())->isPointer($path)) {
            return 'path';
        }
        $from = $operation['from'] ?? null;

        return match ($operation['op'] ?? null) {
            'add', 'replace', 'test' => array_key_exists('value', $operation)
                && json_encode($operation['value'], 0, PatchValue::DEPTH) !== false
                && $this->isPlainJson($operation['value']) ? null : 'value',
            'remove' => null,
            'move', 'copy' => is_string($from) && (new PatchEntryReader())->isPointer($from) ? null : 'from',
            default => 'op',
        };
    }

    /**
     * Whether a patch value holds only JSON values, objects as `stdClass` and finite numbers.
     */
    private function isPlainJson(mixed $value): bool
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return true;
        }
        if (is_float($value)) {
            return is_finite($value);
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif (!is_array($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!$this->isPlainJson($item)) {
                return false;
            }
        }

        return true;
    }
}

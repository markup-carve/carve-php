<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;
use MarkupCarve\Carve\Merge\Absent;
use MarkupCarve\Carve\Merge\JsonValue;
use stdClass;
use function is_array;
use function is_string;

/**
 * Reads decoded RFC 6902 entries into operations. Members an operation does not define are ignored (RFC 6902, 4).
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @internal
 */
final class PatchEntryReader
{
    /**
     * RFC 6901: `~` escapes only `0` and `1`.
     *
     * @var string
     */
    public const BAD_ESCAPE = '/~(?![01])/';

    /**
     * @var int
     */
    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $patch
     *
     * @throws \MarkupCarve\Carve\Json\CarvePatchError
     *
     * @return array<\MarkupCarve\Carve\Json\PatchOperation>
     */
    public function operations(stdClass|array|string|float|int|bool|null $patch): array
    {
        if (!is_array($patch) || !array_is_list($patch)) {
            throw new CarvePatchError('', PatchErrorReason::InvalidPatch, 'the patch is not a list of operations');
        }
        $out = [];
        foreach ($patch as $index => $entry) {
            $out[] = $this->operation($entry, '/' . $index);
        }

        return $out;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $entry
     * @param string $at The pointer of the entry in its patch.
     *
     * @throws \MarkupCarve\Carve\Json\CarvePatchError
     */
    public function operation(stdClass|array|string|float|int|bool|null $entry, string $at): PatchOperation
    {
        if (!$entry instanceof stdClass) {
            throw new CarvePatchError($at, PatchErrorReason::InvalidOperation, 'not an operation');
        }
        $op = $entry->op ?? null;
        $path = $entry->path ?? null;
        if (!is_string($path) || !$this->isPointer($path)) {
            throw new CarvePatchError($at . '/path', PatchErrorReason::InvalidOperation, 'not a JSON pointer');
        }
        $kind = is_string($op) ? PatchOp::tryFrom($op) : null;
        if ($kind === null) {
            throw new CarvePatchError($at . '/op', PatchErrorReason::InvalidOperation, 'unknown operation ' . json_encode($op));
        }
        $value = null;
        $from = null;
        if ($kind === PatchOp::Add || $kind === PatchOp::Replace || $kind === PatchOp::Test) {
            $member = (new JsonValue())->member($entry, 'value');
            if ($member === Absent::Value) {
                throw new CarvePatchError($at . '/value', PatchErrorReason::InvalidOperation, 'missing');
            }
            try {
                $value = $this->value($member);
            } catch (JsonException) {
                // A number past the float range, such as `1e999`, decodes to infinity.
                throw new CarvePatchError($at . '/value', PatchErrorReason::InvalidOperation, 'not a JSON value');
            }
        } elseif ($kind === PatchOp::Move || $kind === PatchOp::Copy) {
            $from = $entry->from ?? null;
            if (!is_string($from) || !$this->isPointer($from)) {
                throw new CarvePatchError($at . '/from', PatchErrorReason::InvalidOperation, 'not a JSON pointer');
            }
        }

        return new PatchOperation($kind, $path, $value, $from);
    }

    public function isPointer(string $pointer): bool
    {
        return ($pointer === '' || $pointer[0] === '/')
            && (!str_contains($pointer, '~') || preg_match(self::BAD_ESCAPE, $pointer) !== 1);
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value A decoded JSON value.
     */
    public function value(stdClass|array|string|float|int|bool|null $value): PatchValue
    {
        return new PatchValue((new TreeNumbers())->text($value, self::FLAGS, PatchValue::DEPTH));
    }

    /**
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public function decoded(PatchValue $value): stdClass|array|string|float|int|bool|null
    {
        return (new JsonValue())->decode($value->json);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonSerializable;

/**
 * One JSON Patch operation (RFC 6902) over the encoded tree, addressed with an RFC 6901 pointer. `value` is set for
 * `add`, `replace` and `test`, `from` for `move` and `copy`; construction refuses any other shape. `json_encode()`
 * gives the RFC 6902 entry; `PatchOperationReader` reads stored ones.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final readonly class PatchOperation implements JsonSerializable
{
    /**
     * @throws \MarkupCarve\Carve\Json\CarvePatchError With a path relative to the operation.
     */
    public function __construct(
        public PatchOp $op,
        public string $path,
        public ?PatchValue $value = null,
        public ?string $from = null,
    ) {
        if (!$this->isPointer($path)) {
            throw new CarvePatchError('/path', PatchErrorReason::InvalidOperation, 'not a JSON pointer');
        }
        $needsValue = $op === PatchOp::Add || $op === PatchOp::Replace || $op === PatchOp::Test;
        if ($needsValue !== ($value !== null)) {
            throw new CarvePatchError(
                '/value',
                PatchErrorReason::InvalidOperation,
                $needsValue ? 'missing' : 'not allowed for ' . $op->value,
            );
        }
        $needsFrom = $op === PatchOp::Move || $op === PatchOp::Copy;
        if ($needsFrom ? $from === null || !$this->isPointer($from) : $from !== null) {
            throw new CarvePatchError(
                '/from',
                PatchErrorReason::InvalidOperation,
                $needsFrom ? 'not a JSON pointer' : 'not allowed for ' . $op->value,
            );
        }
    }

    /**
     * `PatchEntryReader::isPointer()`, without a reader per operation: the diff builds one per changed value.
     */
    private function isPointer(string $pointer): bool
    {
        return ($pointer === '' || $pointer[0] === '/')
            && (!str_contains($pointer, '~') || preg_match(PatchEntryReader::BAD_ESCAPE, $pointer) !== 1);
    }

    /**
     * @return array<string, Json>
     */
    public function toArray(): array
    {
        $out = ['op' => $this->op->value];
        if ($this->from !== null) {
            $out['from'] = $this->from;
        }
        $out['path'] = $this->path;
        if ($this->value !== null) {
            $out['value'] = (new PatchEntryReader())->decoded($this->value);
        }

        return $out;
    }

    /**
     * @return array<string, Json>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}

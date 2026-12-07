<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonSerializable;
use stdClass;

/**
 * One JSON Patch operation (RFC 6902) over the encoded tree, addressed with an RFC 6901 pointer. `value` is a JSON
 * value as `json_decode()` gives it without `$associative` (an object is a `stdClass`); it is set for `add`,
 * `replace` and `test`. `from` is set for `move` and `copy`. `json_encode()` gives the RFC 6902 entry.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 */
final readonly class PatchOperation implements JsonSerializable
{
    /**
     * @param \MarkupCarve\Carve\Json\PatchOp $op
     * @param string $path
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param string|null $from
     */
    public function __construct(
        public PatchOp $op,
        public string $path,
        public stdClass|array|string|float|int|bool|null $value = null,
        public ?string $from = null,
    ) {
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
        if ($this->op === PatchOp::Add || $this->op === PatchOp::Replace || $this->op === PatchOp::Test) {
            $out['value'] = $this->value;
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

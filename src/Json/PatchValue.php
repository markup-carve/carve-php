<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonException;

/**
 * One JSON value of a patch operation, held as its JSON text. A value can be a whole subtree, so it nests as deep as a
 * tree does, past the 512 levels of `Ast\Value\JsonValue`. Build one from the value's JSON text:
 * `new PatchValue(json_encode('text'))`.
 */
final readonly class PatchValue
{
    /**
     * @var int
     */
    public const DEPTH = 100000;

    /**
     * @throws \MarkupCarve\Carve\Json\CarvePatchError
     */
    public function __construct(public string $json)
    {
        if (!$this->valid($json)) {
            throw new CarvePatchError('', PatchErrorReason::InvalidOperation, 'not a JSON value');
        }
    }

    private function valid(string $json): bool
    {
        // Only an exponent or a 309-digit run can decode to infinity, which no JSON text can hold again.
        $finite = preg_match('/\d[eE]|\d{309}/', $json) !== 1;
        // `json_validate()` also refuses what only `DeepJson` reads.
        if ($finite && PHP_VERSION_ID >= 80300 && json_validate($json, self::DEPTH)) {
            return true;
        }
        try {
            $value = DeepJson::decode($json);
            if (!$finite) {
                json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, self::DEPTH);
            }
        } catch (JsonException) {
            return false;
        }

        return true;
    }
}

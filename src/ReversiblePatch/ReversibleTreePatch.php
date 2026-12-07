<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use JsonException;
use JsonSerializable;
use MarkupCarve\Carve\Json\TreePatch;
use stdClass;

/**
 * A version 2 reversible tree patch (C2-T-070): both RFC 6902 operation lists and the fingerprints of both complete
 * endpoints. Construction checks the shape (C2-T-071, C2-T-072), so a value of this class can always be replayed.
 */
final readonly class ReversibleTreePatch implements JsonSerializable
{
    /**
     * @var int
     */
    public const VERSION = 2;

    /**
     * @var string
     */
    private const FINGERPRINT = '/^sha256:[0-9a-f]{64}$/D';

    /**
     * @param array<array<mixed>|\stdClass> $forward The operations from the before tree to the after tree.
     * @param array<array<mixed>|\stdClass> $inverse The operations from the after tree back to the before tree.
     * @param string $beforeFingerprint
     * @param string $afterFingerprint
     * @param int $version
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     */
    public function __construct(
        public array $forward,
        public array $inverse,
        public string $beforeFingerprint,
        public string $afterFingerprint,
        public int $version = self::VERSION,
    ) {
        if ($version !== self::VERSION) {
            throw new CarveReversiblePatchError('/version', ReversiblePatchReason::UnsupportedVersion);
        }
        self::checkFingerprint('beforeFingerprint', $beforeFingerprint);
        self::checkFingerprint('afterFingerprint', $afterFingerprint);
        self::checkOperations('forward', $forward);
        self::checkOperations('inverse', $inverse);
    }

    /**
     * Reads a serialized patch, as `json_encode()` of a patch gives it.
     *
     * @param string $json
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     *
     * @return self
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, false, 100000, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CarveReversiblePatchError('', ReversiblePatchReason::InvalidPatch);
        }
        if (!$data instanceof stdClass) {
            throw new CarveReversiblePatchError('', ReversiblePatchReason::InvalidPatch);
        }

        return self::fromArray(get_object_vars($data));
    }

    /**
     * Reads a patch held as an array with the members of `toArray()`.
     *
     * @param array<mixed> $data
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     *
     * @return self
     */
    public static function fromArray(array $data): self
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
        if ($version !== self::VERSION) {
            throw new CarveReversiblePatchError('/version', ReversiblePatchReason::UnsupportedVersion);
        }
        $fields = [];
        foreach (['beforeFingerprint', 'afterFingerprint'] as $field) {
            $value = $data[$field] ?? null;
            if (!is_string($value)) {
                throw new CarveReversiblePatchError('/' . $field, ReversiblePatchReason::InvalidPatch);
            }
            self::checkFingerprint($field, $value);
            $fields[$field] = $value;
        }
        foreach (['forward', 'inverse'] as $field) {
            $value = $data[$field] ?? null;
            if (!is_array($value) || !array_is_list($value)) {
                throw new CarveReversiblePatchError('/' . $field, ReversiblePatchReason::InvalidPatch);
            }
            $operations = [];
            foreach ($value as $index => $operation) {
                if (!is_array($operation) && !$operation instanceof stdClass) {
                    $at = TreePatch::malformedField($operation) ?? 'op';

                    throw new CarveReversiblePatchError('/' . $field . '/' . $index . '/' . $at, ReversiblePatchReason::InvalidPatch);
                }
                $operations[] = $operation;
            }
            $fields[$field] = $operations;
        }

        return new self($fields['forward'], $fields['inverse'], $fields['beforeFingerprint'], $fields['afterFingerprint']);
    }

    /**
     * @return array{
     *     version: int,
     *     forward: array<array<mixed>|\stdClass>,
     *     inverse: array<array<mixed>|\stdClass>,
     *     beforeFingerprint: string,
     *     afterFingerprint: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'forward' => $this->forward,
            'inverse' => $this->inverse,
            'beforeFingerprint' => $this->beforeFingerprint,
            'afterFingerprint' => $this->afterFingerprint,
        ];
    }

    /**
     * @return array{
     *     version: int,
     *     forward: array<array<mixed>|\stdClass>,
     *     inverse: array<array<mixed>|\stdClass>,
     *     beforeFingerprint: string,
     *     afterFingerprint: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return array<array<mixed>|\stdClass>
     */
    public function operations(PatchDirection $direction): array
    {
        return $direction === PatchDirection::Forward ? $this->forward : $this->inverse;
    }

    private static function checkFingerprint(string $field, string $value): void
    {
        if (preg_match(self::FINGERPRINT, $value) !== 1) {
            throw new CarveReversiblePatchError('/' . $field, ReversiblePatchReason::InvalidPatch);
        }
    }

    /**
     * @param string $field
     * @param array<mixed> $operations
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     */
    private static function checkOperations(string $field, array $operations): void
    {
        if (!array_is_list($operations)) {
            throw new CarveReversiblePatchError('/' . $field, ReversiblePatchReason::InvalidPatch);
        }
        foreach ($operations as $index => $operation) {
            $invalid = TreePatch::malformedField($operation);
            if ($invalid !== null) {
                throw new CarveReversiblePatchError('/' . $field . '/' . $index . '/' . $invalid, ReversiblePatchReason::InvalidPatch);
            }
        }
    }
}

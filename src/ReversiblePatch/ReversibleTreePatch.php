<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use JsonSerializable;
use MarkupCarve\Carve\Json\PatchOperation;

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
    public const FINGERPRINT = '/^sha256:[0-9a-f]{64}$/D';

    /**
     * @param array<\MarkupCarve\Carve\Json\PatchOperation> $forward The operations from the before tree to the after tree.
     * @param array<\MarkupCarve\Carve\Json\PatchOperation> $inverse The operations from the after tree back to the before tree.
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
        $this->checkFingerprint('beforeFingerprint', $beforeFingerprint);
        $this->checkFingerprint('afterFingerprint', $afterFingerprint);
        $this->checkOperations('forward', $forward);
        $this->checkOperations('inverse', $inverse);
    }

    /**
     * @return array{
     *     version: int,
     *     forward: array<\MarkupCarve\Carve\Json\PatchOperation>,
     *     inverse: array<\MarkupCarve\Carve\Json\PatchOperation>,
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
     *     forward: array<\MarkupCarve\Carve\Json\PatchOperation>,
     *     inverse: array<\MarkupCarve\Carve\Json\PatchOperation>,
     *     beforeFingerprint: string,
     *     afterFingerprint: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return array<\MarkupCarve\Carve\Json\PatchOperation>
     */
    public function operations(PatchDirection $direction): array
    {
        return $direction === PatchDirection::Forward ? $this->forward : $this->inverse;
    }

    private function checkFingerprint(string $field, string $value): void
    {
        if (preg_match(self::FINGERPRINT, $value) !== 1) {
            throw new CarveReversiblePatchError('/' . $field, ReversiblePatchReason::InvalidPatch);
        }
    }

    /**
     * @param string $field
     * @param array<object> $operations Declared `PatchOperation`; PHP does not check the items of an array.
     *
     * @throws \MarkupCarve\Carve\ReversiblePatch\CarveReversiblePatchError
     */
    private function checkOperations(string $field, array $operations): void
    {
        if (!array_is_list($operations)) {
            throw new CarveReversiblePatchError('/' . $field, ReversiblePatchReason::InvalidPatch);
        }
        foreach ($operations as $index => $operation) {
            if (!$operation instanceof PatchOperation) {
                throw new CarveReversiblePatchError('/' . $field . '/' . $index, ReversiblePatchReason::InvalidPatch);
            }
        }
    }
}

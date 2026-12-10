<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Json\CarvePatchError;
use MarkupCarve\Carve\Json\PatchErrorReason;
use MarkupCarve\Carve\Json\TreePatch;

/**
 * Creates and replays reversible tree patches over trees the caller has already checked (C2-T-070 to C2-T-072).
 *
 * @internal
 */
final class ReversiblePatcher
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Generated\Document): string $encode `encodeTree`.
     * @param \Closure(string): \MarkupCarve\Carve\Ast\Generated\Document $read The tree reader with the caller's extensions.
     */
    public function __construct(private readonly Closure $encode, private readonly Closure $read)
    {
    }

    public function create(Document $before, Document $after): ReversibleTreePatch
    {
        $old = ($this->encode)($before);
        $new = ($this->encode)($after);
        $patch = new ReversibleTreePatch(
            TreePatch::operations($old, $new),
            TreePatch::operations($new, $old),
            TreePatch::fingerprint($old),
            TreePatch::fingerprint($new),
        );
        $this->replay($old, $patch, PatchDirection::Forward);
        $this->replay($new, $patch, PatchDirection::Inverse);

        return $patch;
    }

    public function apply(Document $tree, ReversibleTreePatch $patch, PatchDirection $direction): Document
    {
        return $this->replay(($this->encode)($tree), $patch, $direction);
    }

    private function replay(string $json, ReversibleTreePatch $patch, PatchDirection $direction): Document
    {
        $forward = $direction === PatchDirection::Forward;
        $input = $forward ? $patch->beforeFingerprint : $patch->afterFingerprint;
        if (TreePatch::fingerprint($json) !== $input) {
            throw new CarveReversiblePatchError('', ReversiblePatchReason::StaleInput);
        }
        try {
            $result = TreePatch::apply($json, $patch->operations($direction), null, $this->read);
        } catch (CarvePatchError $e) {
            $prefix = $e->reason === PatchErrorReason::ResultInvalid ? '/result' : '/' . $direction->value;

            throw new CarveReversiblePatchError($prefix . $e->path, ReversiblePatchReason::ReplayRefused);
        }
        if (TreePatch::fingerprint(($this->encode)($result)) !== ($forward ? $patch->afterFingerprint : $patch->beforeFingerprint)) {
            throw new CarveReversiblePatchError(
                $forward ? '/afterFingerprint' : '/beforeFingerprint',
                ReversiblePatchReason::ResultFingerprintMismatch,
            );
        }

        return $result;
    }
}

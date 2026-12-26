<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * An entry that is open at a line start, above the one below it (C2-I-008, C2-I-118).
 *
 * @internal
 */
final class OpenEntry
{
    /**
     * @param self|null $below
     * @param \MarkupCarve\Carve\Inline\EntryRole $role
     * @param string $code Equal codes stand for entries that what follows treats alike.
     * @param int $start The offset of the opener of a bracket, or -1.
     */
    public function __construct(
        public readonly ?self $below,
        public readonly EntryRole $role,
        public readonly string $code,
        public readonly int $start = -1,
    ) {
    }

    public function isAlike(self $other): bool
    {
        return $this->role === $other->role && $this->code === $other->code && $this->start === $other->start;
    }
}

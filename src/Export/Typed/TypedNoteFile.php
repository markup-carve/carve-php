<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node\Footnote;

/**
 * C2-N-055: the notes of one file, and the file that includes it.
 *
 * @internal
 */
final class TypedNoteFile
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\Node\Footnote>
     */
    public array $notes = [];

    public function __construct(private ?self $outer)
    {
    }

    public function note(string $key): ?Footnote
    {
        for ($file = $this; $file !== null; $file = $file->outer) {
            if (isset($file->notes[$key])) {
                return $file->notes[$key];
            }
        }

        return null;
    }
}

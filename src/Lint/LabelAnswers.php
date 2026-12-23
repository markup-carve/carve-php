<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node\Comment;
use SplObjectStorage;

/**
 * Whether each comment of a parse that hides a `]` starts inside a label (C2-I-077). A prepared parse keeps them, so its
 * next lint runs no block pass.
 *
 * @internal
 */
final class LabelAnswers
{
    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node\Comment, bool>
     */
    private SplObjectStorage $answers;

    public function __construct()
    {
        $this->answers = new SplObjectStorage();
    }

    public function of(Comment $comment): ?bool
    {
        return $this->answers->offsetExists($comment) ? $this->answers->offsetGet($comment) : null;
    }

    public function keep(Comment $comment, bool $inLabel): bool
    {
        $this->answers->offsetSet($comment, $inLabel);

        return $inLabel;
    }
}

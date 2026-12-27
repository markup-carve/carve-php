<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use ArrayObject;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Position;

/**
 * A run of texts that a continued table cell joins (C2-B-184). The value grows in place and becomes a node once, since a
 * node per fragment would copy the whole text each time.
 *
 * @internal
 */
final class JoinedRun
{
    private string $value;

    private ?Position $pos;

    private bool $grown = false;

    /**
     * @var \ArrayObject<int, array{int, int}>|null The source pieces, once the run has no position of its own.
     */
    private ?ArrayObject $pieces = null;

    public function __construct(private readonly Text $first, private readonly ?TypedPositions $positions)
    {
        $this->value = $first->value;
        $this->pos = $first->pos;
    }

    public function length(): int
    {
        return strlen($this->value);
    }

    public function append(Text $node): void
    {
        $before = $this->pos;
        $this->pos = $before !== null && $node->pos !== null && $before->endOffset === $node->pos->startOffset
            ? $this->positions?->typedPosition(
                $this->positions->local($before->startOffset),
                $this->positions->local($node->pos->endOffset),
            ) : null;
        $this->value .= $node->value;
        $this->grown = true;
        if ($this->pos !== null) {
            return;
        }
        $this->pieces ??= new ArrayObject();
        foreach ([$before, $node->pos] as $piece) {
            if ($piece !== null) {
                $this->pieces->append([$piece->startOffset, $piece->endOffset]);
            }
        }
    }

    public function text(): Text
    {
        if (!$this->grown) {
            return $this->first;
        }
        $text = $this->first->withValue($this->value)->withPos($this->pos);
        if ($this->pos === null && $this->pieces !== null && $this->positions !== null) {
            $this->positions->joinedText ??= new JoinedText();
            $this->positions->joinedText->keep($text, $this->pieces);
        }

        return $text;
    }
}

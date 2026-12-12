<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The text of a block with its code spans as written and its other markup as stand-ins (`BacktickKind`).
 *
 * @internal
 */
final class BareText
{
    public string $text = '';

    /**
     * Per byte of `text`, `1` where it is a byte of a text node, else `0`.
     */
    public string $fromText = '';

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public array $leaves = [];

    /**
     * @var list<string> The code spans of the tree, as `start:end`.
     */
    public array $spans = [];

    /**
     * @var array<int, true> The texts whose closing backtick run stands glued before a code or raw span.
     */
    public array $gluedBefore = [];

    /**
     * @var array<int, true> The final text tick before an opening code fence, by byte offset in `text`.
     */
    public array $prefixOffsets = [];

    public bool $gluedAfter = false;

    public bool $hasOtherInline = false;

    public bool $glued = false;

    public function add(string $spelled, bool $fromText): void
    {
        $this->text .= $spelled;
        $this->fromText .= str_repeat($fromText ? '1' : '0', strlen($spelled));
    }
}

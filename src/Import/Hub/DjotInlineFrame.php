<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Node;

/**
 * An open container of the inline tree with the plain text read since its last node.
 *
 * @internal
 */
final class DjotInlineFrame
{
    public string $text = '';

    /**
     * @var array<int, true> The offsets of the escaped characters in the plain text.
     */
    public array $escapes = [];

    /**
     * Where the last empty attribute group ended a word of the plain text.
     */
    public int $wordFloor = 0;

    public DjotInlineTip $tip = DjotInlineTip::None;

    public ?Node $last = null;

    public ?DjotInlineReference $reference = null;

    /**
     * @param \Djot\Node\Node $node
     * @param int $start The source offset of the content.
     * @param bool $inLink
     * @param bool $inImage
     * @param bool $isImage Whether the content is the label of an image.
     * @param bool $opensLine Whether the content starts a continuation line or a note body.
     */
    public function __construct(
        public readonly Node $node,
        public readonly int $start,
        public readonly bool $inLink,
        public readonly bool $inImage,
        public readonly bool $isImage = false,
        public bool $opensLine = false,
    ) {
    }

    public function addText(string $text, bool $escaped): void
    {
        // The 0.1 word keeps a `|` that opens a continuation line or a note body.
        if ($escaped || ($this->opensLine && $this->text === '' && $text[0] === '|')) {
            $this->escapes[strlen($this->text)] = true;
        }
        $this->opensLine = false;
        $this->text .= $text;
        $this->tip = DjotInlineTip::Text;
    }

    public function setTip(DjotInlineTip $tip, ?Node $last = null, ?DjotInlineReference $reference = null): void
    {
        $this->opensLine = false;
        $this->tip = $tip;
        $this->last = $last;
        $this->reference = $reference;
    }
}

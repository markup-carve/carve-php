<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * A run of backticks as written: the lengths it offers as a closer, and as an opener. Only the run of a text can open.
 *
 * @internal
 */
final readonly class BacktickRun
{
    /**
     * @param list<int> $closes
     * @param list<int> $opens
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $text
     * @param list<int> $offsets The backticks of `$text`.
     * @param bool $target Whether the run stands in the target or key of a link, where no escape reaches it.
     */
    public function __construct(
        public array $closes,
        public array $opens = [],
        public ?Node $text = null,
        public array $offsets = [],
        public bool $target = false,
    ) {
    }

    /**
     * This run of a text under the escapes `$escaped`. A backslash is content inside a code span, so a closer counts its
     * escaped backtick and an opener does not.
     *
     * @param array<int, true> $escaped The escaped offsets of the text.
     */
    public function spelled(array $escaped): self
    {
        $closes = [];
        $opens = [];
        $end = ($this->offsets[0] ?? 0) + count($this->offsets);
        foreach (array_reverse($this->offsets) as $at) {
            if ($at === $this->offsets[0] || isset($escaped[$at])) {
                $closes[] = $end - $at;
                $opens[] = isset($escaped[$at]) ? $end - $at - 1 : $end - $at;
                $end = $at;
            }
        }

        return new self(array_reverse($closes), array_reverse($opens), $this->text, $this->offsets);
    }
}

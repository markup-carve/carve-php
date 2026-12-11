<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use JsonSerializable;
use stdClass;

/**
 * The layout facts of one node of the tree (C2-L-047): its RFC 6901 path, its byte range in the source and the
 * facts the source spells. A fact the source does not set is null.
 */
final readonly class LayoutNode implements JsonSerializable
{
    /**
     * @param string $path
     * @param int|null $startOffset Null in a sidecar that leaves the byte range out.
     * @param int|null $endOffset
     * @param array<\MarkupCarve\Carve\Layout\LayoutWrap>|null $wraps
     * @param array<\MarkupCarve\Carve\Layout\LazyComment>|null $lazyComments
     * @param \MarkupCarve\Carve\Layout\OptionSpelling|null $optionSpelling
     * @param \MarkupCarve\Carve\Layout\Attachment|null $attachment
     * @param bool|null $bare
     * @param int|null $contentColumn
     * @param int|null $continuationLines
     * @param \MarkupCarve\Carve\Layout\ContinuationStyle|null $continuationStyle
     * @param bool|null $fenced
     * @param bool|null $hardBreakOpener
     * @param string|null $markerRaw
     * @param int|null $markerColumn
     * @param string|null $metadataSeparatorRaw
     * @param string|null $openerRaw
     * @param string|null $closerRaw
     * @param string|null $rawRef
     * @param \MarkupCarve\Carve\Layout\SourceFormat|null $sourceFormat
     * @param int|null $headerRows
     * @param int|null $blankLinesBefore
     * @param int|null $blankLinesAfter
     */
    public function __construct(
        public string $path,
        public ?int $startOffset = null,
        public ?int $endOffset = null,
        public ?array $wraps = null,
        public ?array $lazyComments = null,
        public ?OptionSpelling $optionSpelling = null,
        public ?Attachment $attachment = null,
        public ?bool $bare = null,
        public ?int $contentColumn = null,
        public ?int $continuationLines = null,
        public ?ContinuationStyle $continuationStyle = null,
        public ?bool $fenced = null,
        public ?bool $hardBreakOpener = null,
        public ?string $markerRaw = null,
        public ?int $markerColumn = null,
        public ?string $metadataSeparatorRaw = null,
        public ?string $openerRaw = null,
        public ?string $closerRaw = null,
        public ?string $rawRef = null,
        public ?SourceFormat $sourceFormat = null,
        public ?int $headerRows = null,
        public ?int $blankLinesBefore = null,
        public ?int $blankLinesAfter = null,
    ) {
    }

    /**
     * The same facts at another byte range.
     */
    public function withByteRange(?int $startOffset, ?int $endOffset): self
    {
        return $this->copy($this->path, $startOffset, $endOffset, $this->wraps, $this->rawRef);
    }

    /**
     * The same facts at another path.
     */
    public function withPath(string $path): self
    {
        return $this->copy($path, $this->startOffset, $this->endOffset, $this->wraps, $this->rawRef);
    }

    /**
     * The same facts without the authored reference spelling (C2-W-075).
     */
    public function withoutRawRef(): self
    {
        return $this->copy($this->path, $this->startOffset, $this->endOffset, $this->wraps, null);
    }

    /**
     * The same facts with other wraps.
     *
     * @param array<\MarkupCarve\Carve\Layout\LayoutWrap>|null $wraps
     */
    public function withWraps(?array $wraps): self
    {
        return $this->copy($this->path, $this->startOffset, $this->endOffset, $wraps, $this->rawRef);
    }

    /**
     * @param string $path
     * @param int|null $startOffset
     * @param int|null $endOffset
     * @param array<\MarkupCarve\Carve\Layout\LayoutWrap>|null $wraps
     * @param string|null $rawRef
     */
    private function copy(string $path, ?int $startOffset, ?int $endOffset, ?array $wraps, ?string $rawRef): self
    {
        return new self(
            $path,
            $startOffset,
            $endOffset,
            $wraps,
            $this->lazyComments,
            $this->optionSpelling,
            $this->attachment,
            $this->bare,
            $this->contentColumn,
            $this->continuationLines,
            $this->continuationStyle,
            $this->fenced,
            $this->hardBreakOpener,
            $this->markerRaw,
            $this->markerColumn,
            $this->metadataSeparatorRaw,
            $this->openerRaw,
            $this->closerRaw,
            $rawRef,
            $this->sourceFormat,
            $this->headerRows,
            $this->blankLinesBefore,
            $this->blankLinesAfter,
        );
    }

    /**
     * The JSON shape (C2-L-047), facts in the order the builders write them.
     *
     * @return array<string, string|int|bool|\stdClass|array<string, string>|array<array<string|int>>>
     */
    public function jsonSerialize(): array
    {
        $facts = [
            'path' => $this->path,
            'startOffset' => $this->startOffset,
            'endOffset' => $this->endOffset,
            'attachment' => $this->attachment?->value,
            'bare' => $this->bare,
            'contentColumn' => $this->contentColumn,
            'continuationLines' => $this->continuationLines,
            'continuationStyle' => $this->continuationStyle?->value,
            'fenced' => $this->fenced,
            'hardBreakOpener' => $this->hardBreakOpener,
            'lazyComments' => $this->lazyComments === null ? null : $this->commentArrays($this->lazyComments),
            'markerRaw' => $this->markerRaw,
            'markerColumn' => $this->markerColumn,
            'metadataSeparatorRaw' => $this->metadataSeparatorRaw,
            'openerRaw' => $this->openerRaw,
            'closerRaw' => $this->closerRaw,
            'optionSpelling' => $this->optionSpelling === null ? null : $this->spellingJson($this->optionSpelling),
            'rawRef' => $this->rawRef,
            'sourceFormat' => $this->sourceFormat?->value,
            'headerRows' => $this->headerRows,
            'blankLinesBefore' => $this->blankLinesBefore,
            'blankLinesAfter' => $this->blankLinesAfter,
            'wraps' => $this->wraps === null ? null : $this->wrapArrays($this->wraps),
        ];
        $out = [];
        foreach ($facts as $key => $value) {
            if ($value !== null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Layout\LazyComment> $comments
     *
     * @return array<array{int, int, string}>
     */
    private function commentArrays(array $comments): array
    {
        $out = [];
        foreach ($comments as $comment) {
            $out[] = [$comment->start, $comment->end, $comment->value];
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Layout\LayoutWrap> $wraps
     *
     * @return array<array<string, string|int>>
     */
    private function wrapArrays(array $wraps): array
    {
        $out = [];
        foreach ($wraps as $wrap) {
            $out[] = $wrap->jsonSerialize();
        }

        return $out;
    }

    /**
     * The schema wants an object; an empty array would encode as `[]`.
     *
     * @return \stdClass|array<string, string>
     */
    private function spellingJson(OptionSpelling $spelling): stdClass|array
    {
        $spellings = $spelling->jsonSerialize();

        return $spellings === [] ? new stdClass() : $spellings;
    }
}

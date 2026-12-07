<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * Internal engine type.
 *
 * @internal
 */
final readonly class TypedDiagnostic
{
    /**
     * @param \MarkupCarve\Carve\Diagnostics\DiagnosticCode $code
     * @param \MarkupCarve\Carve\Diagnostics\Severity $severity
     * @param \MarkupCarve\Carve\Diagnostics\Channel $channel
     * @param string $message
     * @param string|null $path
     * @param \MarkupCarve\Carve\Diagnostics\ByteRange|null $range
     * @param string|null $file
     * @param string|null $foreignType
     * @param list<\MarkupCarve\Carve\Diagnostics\IncludeSite>|null $includedBy
     * @param int|null $sourceLine
     * @param \MarkupCarve\Carve\Diagnostics\Fidelity|null $fidelity
     * @param \MarkupCarve\Carve\Diagnostics\Confidence|null $confidence
     */
    public function __construct(
        public DiagnosticCode $code,
        public Severity $severity,
        public Channel $channel,
        public string $message,
        public ?string $path = null,
        public ?ByteRange $range = null,
        public ?string $file = null,
        public ?string $foreignType = null,
        public ?array $includedBy = null,
        public ?int $sourceLine = null,
        public ?Fidelity $fidelity = null,
        public ?Confidence $confidence = null,
    ) {
    }

    public static function fromLegacy(Diagnostic $entry): ?self
    {
        $code = DiagnosticCode::tryFrom($entry->code);
        if ($code === null) {
            return null;
        }
        $range = $entry->startOffset >= 0 && $entry->endOffset >= $entry->startOffset
            ? new ByteRange($entry->startOffset, $entry->endOffset) : null;

        return new self(
            $code,
            $entry->severity,
            $entry->channel,
            $entry->message,
            $entry->path,
            $range,
            $entry->file,
            $entry->foreignType,
            $entry->includedBy === null ? null : array_values($entry->includedBy),
            $entry->sourceLine,
            $entry->fidelity,
            $entry->confidence,
        );
    }

    /**
     * The public diagnostic of the same entry.
     */
    public function toPublic(): Diagnostic
    {
        return new Diagnostic(
            $this->code->value,
            $this->severity,
            $this->channel,
            $this->message,
            $this->path,
            $this->range->startOffset ?? -1,
            $this->range->endOffset ?? -1,
            $this->file,
            $this->foreignType,
            $this->includedBy,
            $this->sourceLine,
            $this->fidelity,
            $this->confidence,
        );
    }

    /**
     * @return array<string, string|int|array<string, int>|array<array<string, string|array<string, int>>>>
     */
    public function toArray(): array
    {
        return $this->toPublic()->toArray();
    }
}

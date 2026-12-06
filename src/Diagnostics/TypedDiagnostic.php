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
     * @param list<array{file?: string, range: array{startOffset: int, endOffset: int}}>|null $includedBy
     * @param string|null $confidence
     * @param string|null $fidelity
     * @param int|null $sourceLine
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
        public ?string $fidelity = null,
        public ?string $confidence = null,
    ) {
    }

    public static function fromLegacy(Diagnostic $entry): ?self
    {
        $code = DiagnosticCode::tryFrom($entry->code);
        $severity = Severity::tryFrom($entry->severity);
        $channel = Channel::tryFrom($entry->channel);
        if ($code === null || $severity === null || $channel === null) {
            return null;
        }
        $range = $entry->startOffset >= 0 && $entry->endOffset >= $entry->startOffset
            ? new ByteRange($entry->startOffset, $entry->endOffset) : null;

        return new self(
            $code,
            $severity,
            $channel,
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
            $this->severity->value,
            $this->channel->value,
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
     * @return array<string, string|int|array<string, int>|list<array{file?: string, range: array<string, int>}>>
     */
    public function toArray(): array
    {
        $out = [
            'code' => $this->code->value,
            'severity' => $this->severity->value,
            'channel' => $this->channel->value,
            'message' => $this->message,
        ];
        if ($this->path !== null) {
            $out['path'] = $this->path;
        }
        if ($this->range !== null) {
            $out['range'] = $this->range->toArray();
        }
        if ($this->file !== null) {
            $out['file'] = $this->file;
        }
        if ($this->foreignType !== null) {
            $out['foreignType'] = $this->foreignType;
        }
        if ($this->includedBy !== null) {
            $out['includedBy'] = $this->includedBy;
        }
        if ($this->sourceLine !== null) {
            $out['sourceLine'] = $this->sourceLine;
        }
        if ($this->fidelity !== null) {
            $out['fidelity'] = $this->fidelity;
        }
        if ($this->confidence !== null) {
            $out['confidence'] = $this->confidence;
        }

        return $out;
    }
}

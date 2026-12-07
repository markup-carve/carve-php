<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * One entry of the parse, render-loss or import-assessment channel (C2-A-173). The range is in UTF-8 bytes of the file
 * `file` names, or of the top-level document when `file` is null (C2-N-063).
 */
final class Diagnostic
{
    /**
     * @param string $code
     * @param \MarkupCarve\Carve\Diagnostics\Severity $severity
     * @param \MarkupCarve\Carve\Diagnostics\Channel $channel
     * @param string $message
     * @param string|null $path RFC 6901 pointer of the node the entry is about; the empty pointer is the document.
     * @param int $startOffset -1 when there is no range.
     * @param int $endOffset
     * @param string|null $file
     * @param string|null $foreignType C2-M-081: the HTML node an importer entry is about.
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite>|null $includedBy C2-T-020: include sites from outermost to
     *   innermost.
     * @param int|null $sourceLine The 1-based input line an import assessment is about.
     * @param \MarkupCarve\Carve\Diagnostics\Fidelity|null $fidelity How an import kept the construct.
     * @param \MarkupCarve\Carve\Diagnostics\Confidence|null $confidence
     */
    public function __construct(
        public readonly string $code,
        public readonly Severity $severity,
        public readonly Channel $channel,
        public readonly string $message,
        public readonly ?string $path = null,
        public readonly int $startOffset = -1,
        public readonly int $endOffset = -1,
        public readonly ?string $file = null,
        public readonly ?string $foreignType = null,
        public readonly ?array $includedBy = null,
        public readonly ?int $sourceLine = null,
        public readonly ?Fidelity $fidelity = null,
        public readonly ?Confidence $confidence = null,
    ) {
    }

    /**
     * The JSON shape of the entry (C2-A-173).
     *
     * @return array<string, string|int|array<string, int>|array<array<string, string|array<string, int>>>>
     */
    public function toArray(): array
    {
        $out = [
            'code' => $this->code,
            'severity' => $this->severity->value,
            'channel' => $this->channel->value,
            'message' => $this->message,
        ];
        if ($this->path !== null) {
            $out['path'] = $this->path;
        }
        if ($this->startOffset >= 0) {
            $out['range'] = ['startOffset' => $this->startOffset, 'endOffset' => $this->endOffset];
        }
        if ($this->file !== null) {
            $out['file'] = $this->file;
        }
        if ($this->foreignType !== null) {
            $out['foreignType'] = $this->foreignType;
        }
        if ($this->includedBy !== null) {
            $sites = [];
            foreach ($this->includedBy as $site) {
                $sites[] = $site->toArray();
            }
            $out['includedBy'] = $sites;
        }
        if ($this->sourceLine !== null) {
            $out['sourceLine'] = $this->sourceLine;
        }
        if ($this->fidelity !== null) {
            $out['fidelity'] = $this->fidelity->value;
        }
        if ($this->confidence !== null) {
            $out['confidence'] = $this->confidence->value;
        }

        return $out;
    }
}

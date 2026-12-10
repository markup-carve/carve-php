<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use JsonSerializable;

/**
 * One entry of the diagnostics record (C2-A-173). The range is in UTF-8 bytes of the file
 * `file` names, or of the top-level document when `file` is null (C2-N-063).
 *
 * @phpstan-type DiagnosticJson array<string, string|int|array<string, int>|array<array<string, string|array<string, int>>>>
 */
final readonly class Diagnostic implements JsonSerializable
{
    /**
     * @param string $code A code of `data/lint-rules.json` (`knownCode()`), or an importer's own code.
     * @param \MarkupCarve\Carve\Diagnostics\Severity $severity
     * @param \MarkupCarve\Carve\Diagnostics\Channel $channel
     * @param string $message
     * @param string|null $path RFC 6901 pointer of the node the entry is about; the empty pointer is the document.
     * @param \MarkupCarve\Carve\Diagnostics\ByteRange|null $range Null where the entry has no position in source.
     * @param string|null $file
     * @param string|null $foreignType C2-M-081: the HTML node an importer entry is about.
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite>|null $includedBy C2-T-020: include sites from outermost to
     *   innermost.
     * @param int|null $sourceLine The 1-based input line an import assessment is about.
     * @param \MarkupCarve\Carve\Diagnostics\Fidelity|null $fidelity How an import kept the construct.
     * @param \MarkupCarve\Carve\Diagnostics\Confidence|null $confidence
     */
    public function __construct(
        public string $code,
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

    /**
     * The code as a catalog code, or null for a code the catalog does not list.
     */
    public function knownCode(): ?DiagnosticCode
    {
        return DiagnosticCode::tryFrom($this->code);
    }

    /**
     * The JSON shape of the entry (C2-T-020).
     *
     * @return array<string, string|int|array<string, int>|array<array<string, string|array<string, int>>>>
     */
    public function jsonSerialize(): array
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
        if ($this->range !== null) {
            $out['range'] = $this->range->jsonSerialize();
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
                $sites[] = $site->jsonSerialize();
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

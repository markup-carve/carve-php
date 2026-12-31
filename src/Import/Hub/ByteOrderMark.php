<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;

/**
 * The byte-order mark in front of a Markdown or GFM file. It is no text of the file, but ranges count its bytes.
 *
 * @internal
 */
final readonly class ByteOrderMark
{
    /**
     * @var string
     */
    private const MARK = "\u{FEFF}";

    private int $bytes;

    /**
     * The input without its mark. A second mark is text.
     */
    public string $text;

    /**
     * @param string $input
     * @param bool $dropped False keeps the mark, for a format that reads it itself.
     */
    public function __construct(string $input, bool $dropped = true)
    {
        $this->bytes = $dropped && str_starts_with($input, self::MARK) ? strlen(self::MARK) : 0;
        $this->text = $this->bytes === 0 ? $input : substr($input, $this->bytes);
    }

    /**
     * The entries about the text as entries about the input.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function placed(array $diagnostics): array
    {
        return $this->bytes === 0 ? $diagnostics : array_map($this->moved(...), $diagnostics);
    }

    /**
     * What league/commonmark must get to read this text: it drops one mark itself.
     */
    public function forLibrary(): string
    {
        return $this->bytes === 0 ? $this->text : self::MARK . self::MARK . $this->text;
    }

    private function moved(Diagnostic $d): Diagnostic
    {
        return $d->range === null ? $d : new Diagnostic(
            new RecordCode($d->code->value),
            $d->severity,
            $d->channel,
            $d->message,
            $d->path,
            new ByteRange($d->range->startOffset + $this->bytes, $d->range->endOffset + $this->bytes),
            $d->file,
            $d->foreignType,
            $d->includedBy,
            $d->sourceLine,
            $d->fidelity,
            $d->confidence,
        );
    }
}

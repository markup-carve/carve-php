<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Options;

/**
 * C2-T-015, C2-T-053: neither a report nor the output replaces a file that an include of an input read.
 *
 * @internal
 */
final class IncludeOverwrite
{
    /**
     * @param \MarkupCarve\Carve\Cli\IncludedFiles $read The files that the run itself reads.
     * @param array<string, string> $reports The path of each report flag, by the name of the flag.
     * @param \MarkupCarve\Carve\Cli\OutputFile|null $output
     * @param bool $isStrict A strict run fails at its first loss, so its output is compared before that.
     */
    public function __construct(
        private readonly IncludedFiles $read,
        private readonly array $reports,
        private readonly ?OutputFile $output,
        private readonly bool $isStrict,
    ) {
    }

    /**
     * Whether the files have to be known before the product.
     */
    public function isEarly(string $source): bool
    {
        return ($this->reports !== [] || ($this->isStrict && $this->output !== null)) && str_contains($source, '{{');
    }

    public function before(IncludedFiles $files, string $source, Options $options): void
    {
        $included = $files->of($source, $options);
        $this->output?->refuse($included);
        (new ReportPaths())->checkIncluded($this->reports, $included);
    }

    /**
     * The output is written after the last input, so the files that this one read are still whole.
     */
    public function after(): void
    {
        $this->output?->refuse($this->read->paths());
    }
}

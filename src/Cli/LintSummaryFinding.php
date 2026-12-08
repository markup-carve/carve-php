<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * One finding as the `lint --llms` summary groups it (C2-T-062).
 *
 * @internal
 */
final class LintSummaryFinding
{
    public function __construct(
        public readonly string $code,
        public readonly ?int $line,
        public readonly ?int $column,
        public readonly ?string $file,
    ) {
    }
}

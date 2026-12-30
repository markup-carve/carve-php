<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * `--strict-losses` with `--max-render-losses` on an HTML render (C2-T-026, C2-T-029). The command caps the losses
 * itself, since the failure line names the number of all of them.
 *
 * @internal
 */
final readonly class StrictLossGate
{
    private int $limit;

    private bool $strict;

    /**
     * @param array<string, mixed> $options A cap that is no count is left for the option check to refuse.
     */
    public function __construct(private array $options)
    {
        $limit = array_key_exists('maxLosses', $options) ? $options['maxLosses'] : 100;
        $this->limit = is_int($limit) ? $limit : -1;
        $this->strict = ($options['strictLosses'] ?? false) === true && $this->limit >= 0;
    }

    /**
     * @return array<string, mixed> The options of the render.
     */
    public function renderOptions(): array
    {
        return $this->strict ? ['maxLosses' => PHP_INT_MAX] + $this->options : $this->options;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     */
    public function refuses(array $losses): bool
    {
        return $this->strict && $losses !== [];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function kept(array $losses): array
    {
        return $this->strict ? array_slice($losses, 0, $this->limit) : $losses;
    }

    public function message(string $display, int $count): string
    {
        return "carve[render-loss]: {$display}: {$count} render losses under --strict-losses\n";
    }
}

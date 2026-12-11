<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;

/**
 * The plan reason of a passes run, written on first read: it costs a whole plan write of the tree, and the Stage B
 * route never reads it.
 *
 * @internal
 */
final class PlanWhy
{
    /**
     * @var (\Closure(): ?string)|null
     */
    private ?Closure $resolve;

    private ?string $reason = null;

    /**
     * @param \Closure(): ?string $resolve
     */
    public function __construct(Closure $resolve)
    {
        $this->resolve = $resolve;
    }

    public function reason(): ?string
    {
        if ($this->resolve !== null) {
            $this->reason = ($this->resolve)();
            $this->resolve = null;
        }

        return $this->reason;
    }
}

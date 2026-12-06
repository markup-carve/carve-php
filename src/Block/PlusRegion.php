<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * The attachment region of an effective plus (C2-B-246 to C2-B-251): its host, the virtual continuation prefix and
 * the target once a block opens.
 *
 * @internal
 */
final class PlusRegion
{
    public ?Frame $target = null;

    public ?Frame $closedAtStart = null;

    /**
     * The column the virtual prefix ends at, the quote base inside it, and the column before the host's own padding.
     */
    public int $col = 0;

    public int $base = 0;

    public int $stripCol = 0;

    public bool $stripped = false;

    public function __construct(
        public readonly int $host,
        public readonly Frame $hostFrame,
        public readonly string $prefix,
        public readonly PlusEvent $event,
    ) {
    }

    /**
     * C2-B-251: the prefix through every open container from the document down to the host.
     *
     * @param array<int, \MarkupCarve\Carve\Block\Frame> $stack
     * @param int $host
     * @param \MarkupCarve\Carve\Block\PlusEvent $event
     *
     * @return self
     */
    public static function build(array $stack, int $host, PlusEvent $event): self
    {
        $prefix = '';
        $col = 0;
        $base = 0;
        $stripCol = 0;
        $stripped = false;
        for ($k = 1; $k <= $host; $k++) {
            $f = $stack[$k];
            if ($f->kind === Frame::QUOTE) {
                $prefix .= '> ';
                $col += 2;
                $base = $col;
                $stripped = false;
            } elseif ($f->kind === Frame::ITEM || $f->kind === Frame::DESC || $f->kind === Frame::FOOTNOTE) {
                $stripCol = $col;
                $stripped = true;
                $pad = $f->contentCol + $base - $col;
                if ($pad > 0) {
                    $prefix .= str_repeat(' ', $pad);
                    $col += $pad;
                }
            }
        }
        $region = new self($host, $stack[$host], $prefix, $event);
        $region->col = $col;
        $region->base = $base;
        $region->stripCol = $stripCol;
        $region->stripped = $stripped;
        $event->prefix = $prefix;

        return $region;
    }
}

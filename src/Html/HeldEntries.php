<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use SplMinHeap;

/**
 * Render-loss entries held back by RenderLog, smallest source offset first.
 *
 * @internal
 * @extends \SplMinHeap<array{0: int, 1: int, 2: \MarkupCarve\Carve\Html\RenderLoss}>
 */
final class HeldEntries extends SplMinHeap
{
}

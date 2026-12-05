<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * Internal engine type.
 *
 * @internal
 */
enum Channel: string
{
    case Parse = 'parse';
    case Lint = 'lint';
    case RenderLoss = 'render-loss';
    case ImportLoss = 'import-loss';
    case ImportAssessment = 'import-assessment';
}

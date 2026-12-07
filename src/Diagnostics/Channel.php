<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * The channel a diagnostic belongs to (C2-A-173).
 */
enum Channel: string
{
    case Parse = 'parse';
    case Lint = 'lint';
    case RenderLoss = 'render-loss';
    case ImportLoss = 'import-loss';
    case ImportAssessment = 'import-assessment';
}

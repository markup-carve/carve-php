<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

/**
 * C2-X-083: one node of the structured output an extension renderer returns. The host checks the whole tree (C2-X-084)
 * and serializes it (C2-X-085); the five kinds are `Element`, `Text`, `Fragment`, `Content` and `Raw`.
 */
interface OutputNode
{
}

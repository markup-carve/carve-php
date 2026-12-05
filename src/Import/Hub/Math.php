<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Inline\AbstractStringContainer;

/**
 * Dollar math of the 0.1 importer: `$x$` inline, `$$x$$` display, both inline in their paragraph.
 *
 * @internal
 */
final class Math extends AbstractStringContainer
{
    public function __construct(string $contents, public readonly bool $display = false)
    {
        parent::__construct($contents);
    }
}

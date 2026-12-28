<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * The text of a character reference, apart from the text around it until the addresses are linked.
 *
 * @internal
 */
final class ReferencedText extends AbstractInline
{
    public function __construct(public readonly string $text)
    {
        parent::__construct();
    }
}

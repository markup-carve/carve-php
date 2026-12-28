<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Image;

/**
 * The inline nodes whose source holds a blank line, which ends their paragraph.
 *
 * @internal
 */
final readonly class BlankLineNodes
{
    private NodeRead $read;

    public function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * Whether `$node` ends its paragraph, its line ends in any form. The writer folds the blank line of a code span.
     */
    public function endsParagraph(Node $node): bool
    {
        $text = $node instanceof Image ? (string)$node->alt : $this->read->value($node);

        return strpbrk($text, "\r\n") !== false && !$node instanceof Code && preg_match('/(?:\r\n?+|\n)[ \t]*[\r\n]/', $text) === 1;
    }
}

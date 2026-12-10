<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use RuntimeException;

/**
 * A comment in an inline list: the list is written again without the line breaks C2-H-069 drops. Thrown only for
 * lists that hold a comment, so lists without one pay no check per node.
 *
 * @internal
 */
final class CommentInList extends RuntimeException
{
}

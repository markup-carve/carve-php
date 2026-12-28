<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\InlineExtension;

/**
 * How a source spells its inline extensions, without what the lines and cells around them add.
 *
 * @internal
 */
final readonly class ExtensionSpelling
{
    private NodeRead $read;

    public function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * The name of `$extension` and what stands between its brackets in the `$source` that it was read from.
     */
    public function in(string $source, InlineExtension $extension): string
    {
        $pos = $this->read->pos($extension);
        if ($pos === null) {
            return '';
        }
        $start = $pos->startOffset + strlen($extension->name) + 2;
        $last = $extension->children[count($extension->children) - 1] ?? null;
        $from = $last instanceof Node ? $this->read->pos($last)?->endOffset : null;
        $end = strpos($source, ']', $from ?? $start);

        return $end === false ? '' : $this->of($extension->name, substr($source, $start, $end - $start));
    }

    /**
     * The same for an extension that is written as `$body`. Blanks and quote marks at a line end and the backslash of a pipe
     * belong to what is around it.
     */
    public function of(string $name, string $body): string
    {
        return $name . '[' . preg_replace('/[ \t]*(?:\r\n?|\n)[ \t>]*/', "\n", str_replace('\\|', '|', $body));
    }
}

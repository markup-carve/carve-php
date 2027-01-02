<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * Where the delimiter runs of two neighbors of an inline list touch in Markdown.
 *
 * @internal
 */
final class TypedMarkdownSeams
{
    /**
     * What stands before the next inline list, where that is the content of a flattened node: the end of the text and the
     * inline that wrote it.
     *
     * @var array{string, \MarkupCarve\Carve\Ast\InlineContent|null}
     */
    private array $around = ['', null];

    public function __construct(private readonly TypedMarkdownNodes $nodes)
    {
    }

    /**
     * Takes what stands before the list that is about to be written.
     *
     * @return array{string, \MarkupCarve\Carve\Ast\InlineContent|null}
     */
    public function enter(): array
    {
        $around = $this->around;
        $this->around = ['', null];

        return $around;
    }

    /**
     * Tells the content of `$node` what stands before it, where Markdown writes nothing around that content.
     */
    public function pass(InlineContent $node, string $before, ?InlineContent $previous): void
    {
        if (!$node instanceof Span || $this->nodes->attrs($node->attrs)?->exact('abbr') === null) {
            $this->around = [substr($before, -16), $previous];
        }
    }

    /**
     * `$out` in front of a link: a literal `!` at its end would turn the link into an image.
     */
    public function beforeLink(string $out): string
    {
        if (!str_ends_with($out, '!')) {
            return $out;
        }
        $slashes = 0;
        while (($out[-2 - $slashes] ?? '') === '\\') {
            $slashes++;
        }

        return $slashes % 2 === 0 ? substr($out, 0, -1) . '\\!' : $out;
    }

    /**
     * Markdown::lastWritten(): the last inline of `$node` that writes something, also inside flattened nodes.
     */
    public function lastWritten(InlineContent $node): ?InlineContent
    {
        $flattened = $this->nodes->flattened($node);
        if ($flattened === null) {
            return $node instanceof Comment || ($node instanceof Text && $node->value === '') ? null : $node;
        }
        for ($at = count($flattened) - 1; $at >= 0; $at--) {
            $last = $this->lastWritten($flattened[$at]);
            if ($last !== null) {
                return $last;
            }
        }

        return null;
    }
}

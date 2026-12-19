<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * Whitespace in the source-backed leaf content of the writer's authored fallback (C2-W-088, carve-js
 * `write-authored-content.ts`).
 *
 * @internal
 */
final class AuthoredContent
{
    public function __construct(private readonly NodeRead $nodeRead)
    {
    }

    /**
     * C2-W-016, C2-W-022, C2-W-024, C2-W-059: the authored content with no blank ending a line but a hard break's one
     * space, and each later line without its leading blanks, except that a line inside a multiline braced comment
     * loses only the host indentation, so the canonical space before the comment's closer stays. Null where a lone
     * CR ends a line.
     *
     * @param string $text The content lines, without container prefixes.
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     * @param string $authored The source.
     * @param int $from Where the leaf's first inline node starts in `$authored`.
     * @param string $prefix The container prefix of the content's last line break, '' where it shows none.
     * @param string|null $quotes The pattern of the quote markers the first line stands behind.
     */
    public function normalize(string $text, Node $leaf, string $authored, int $from, string $prefix, ?string $quotes): ?string
    {
        if (preg_match('/\r[ \t]*(?:\n|$)/', $text) === 1) {
            return null;
        }
        $trimmed = (string)preg_replace_callback(
            '/(\\\\*)[ \t]+\n/',
            fn (array $m): string => strlen($m[1]) % 2 === 0 ? $m[1] . "\n" : $m[1] . " \n",
            $text,
        );
        if (!str_contains($trimmed, Marks::COMMENT_OPEN) || !str_contains($trimmed, "\n")) {
            return (string)preg_replace('/\n[ \t]+/', "\n", $trimmed);
        }
        $children = $this->nodeRead->childList($leaf);
        $continuation = $this->bracedCommentContinuationLines($children);
        if ($continuation === []) {
            return (string)preg_replace('/\n[ \t]+/', "\n", $trimmed);
        }
        $head = $children === [] ? null : $this->nodeRead->pos(array_values($children)[0]);
        $firstLine = $head->startLine ?? $this->nodeRead->pos($leaf)->startLine ?? 1;
        $indent = '/^[ \t]{0,' . $this->contentIndent($authored, $from, $prefix, $quotes) . '}/';
        $lines = explode("\n", $trimmed);
        foreach ($lines as $index => $line) {
            if ($index === 0) {
                continue;
            }
            $lines[$index] = (string)preg_replace(
                isset($continuation[$firstLine + $index]) ? $indent : '/^[ \t]+/',
                '',
                $line,
            );
        }

        return implode("\n", $lines);
    }

    /**
     * The host indentation, not quote markers, before the leaf's first inline node; none behind a line break's prefix.
     */
    private function contentIndent(string $authored, int $from, string $prefix, ?string $quotes): int
    {
        if ($prefix !== '') {
            return 0;
        }
        $newline = $from === 0 ? false : strrpos($authored, "\n", $from - 1 - strlen($authored));
        $start = $newline === false ? 0 : $newline + 1;
        $leading = substr($authored, $start, $from - $start);
        // The quote markers take the host indentation before them off each later line too, as of `- > `.
        $marked = $quotes !== null && preg_match('/^.*' . Position::QUOTE_PREFIX . '/', $leading, $m) === 1 ? strlen($m[0]) : 0;

        return strlen($leading) - $marked;
    }

    /**
     * The source lines after the first of each multiline braced comment below `$nodes`, up to its last.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, true>
     */
    private function bracedCommentContinuationLines(array $nodes): array
    {
        $lines = [];
        $pending = array_values($nodes);
        while (($node = array_pop($pending)) !== null) {
            $pos = $this->nodeRead->pos($node);
            if (
                $node instanceof Comment && $node->form === CommentForm::Braced && str_contains($node->value, "\n")
                && $pos !== null
            ) {
                for ($line = $pos->startLine + 1; $line <= $pos->endLine; $line++) {
                    $lines[$line] = true;
                }
            }
            array_push($pending, ...array_values($this->nodeRead->childList($node)));
        }

        return $lines;
    }
}

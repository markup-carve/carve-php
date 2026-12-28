<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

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
     * C2-W-016, C2-W-022, C2-W-024: the authored content with no blank ending a line but a hard break's one space, and
     * each later line without its indentation, which is not content, also inside a comment (C2-I-002). A closer that
     * starts its line takes the one space of C2-W-059. Null where a lone CR ends a line.
     *
     * @param string $text The content lines, without container prefixes.
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     */
    public function normalize(string $text, Node $leaf): ?string
    {
        if (preg_match('/\r[ \t]*(?:\n|$)/', $text) === 1) {
            return null;
        }
        $trimmed = (string)preg_replace_callback(
            '/(\\\\*)[ \t]+\n/',
            fn (array $m): string => strlen($m[1]) % 2 === 0 ? $m[1] . "\n" : $m[1] . " \n",
            $text,
        );
        $flush = (string)preg_replace('/\n[ \t]+/', "\n", $trimmed);
        if (!str_contains($flush, "\n" . Marks::COMMENT_CLOSE)) {
            return $flush;
        }
        $children = $this->nodeRead->childList($leaf);
        $continuation = $this->bracedCommentContinuationLines($children);
        $head = $children === [] ? null : $this->nodeRead->pos(array_values($children)[0]);
        $firstLine = $head->startLine ?? $this->nodeRead->pos($leaf)->startLine ?? 1;
        $lines = explode("\n", $flush);
        foreach ($lines as $index => $line) {
            if (isset($continuation[$firstLine + $index]) && str_starts_with($line, Marks::COMMENT_CLOSE)) {
                $lines[$index] = ' ' . $line;
            }
        }

        return implode("\n", $lines);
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

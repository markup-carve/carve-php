<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Inline\Chars;
use function strlen;

/**
 * The fixes that write a bare `*` or `/`, which is text next to a word character (C2-I-047, C2-I-048). A fix that would
 * not make its span is left out (C2-T-049).
 *
 * @internal
 */
final class FixBareMarks
{
    /**
     * @var array<string, class-string<\MarkupCarve\Carve\Ast\Node>>
     */
    private const SPANS = [
        'markdown-strong-double-star' => Strong::class,
        'djot-emphasis-underscore' => Emphasis::class,
    ];

    /**
     * The mark that a fix writes would stand next to a word character, so the fix needs no parse to be left out.
     */
    public function isBesideWord(string $source, Diagnostic $entry): bool
    {
        $range = $entry->range;

        return $range !== null && isset(self::SPANS[$entry->code->value])
            && (Chars::isWord(Chars::before($source, $range->startOffset)) || Chars::isWord(Chars::at($source, $range->endOffset)));
    }

    /**
     * The edits of a pass that made no span at their place.
     *
     * @param \MarkupCarve\Carve\Cli\FixFindings $fixed
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     * @param \MarkupCarve\Carve\Cli\FixMap $map
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\ByteRange> In the source before the pass.
     */
    public function withoutSpan(FixFindings $fixed, array $edits, FixMap $map): array
    {
        $edits = array_filter($this->written($edits), fn (FixEdit $edit): bool => !$this->isPlain($fixed->source, $edit, $map));
        if ($edits === []) {
            return [];
        }
        $spans = $this->spans($fixed->document());
        $kept = [];
        foreach ($edits as $edit) {
            $start = $map->before($edit->start);
            $end = $start + strlen($edit->text);
            $found = $spans[self::SPANS[$edit->code]][$start] ?? null;
            // The range of a span takes in the attributes behind its last mark.
            if ($found !== $end && ($found === null || $found < $end || $fixed->source[$end] !== '{')) {
                $kept[] = $this->start($edit->start);
            }
        }

        return $kept;
    }

    /**
     * The start of every edit that writes a bare mark.
     *
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    public function starts(array $edits): array
    {
        return array_map(fn (FixEdit $edit): ByteRange => $this->start($edit->start), $this->written($edits));
    }

    /**
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     *
     * @return list<\MarkupCarve\Carve\Cli\FixEdit>
     */
    private function written(array $edits): array
    {
        return array_values(array_filter($edits, static fn (FixEdit $edit): bool => isset(self::SPANS[$edit->code])));
    }

    /**
     * Words between whitespace: these marks always make a span, so the tree is not walked for them.
     */
    private function isPlain(string $source, FixEdit $edit, FixMap $map): bool
    {
        $start = $map->before($edit->start);

        return ctype_alnum(str_replace(' ', '', substr($edit->text, 1, -1)))
            && Chars::isSpace(Chars::before($source, $start)) && Chars::isSpace(Chars::at($source, $start + strlen($edit->text)));
    }

    private function start(int $offset): ByteRange
    {
        return new ByteRange($offset, $offset + 1);
    }

    /**
     * The end of each span by its class and its start.
     *
     * @return array<string, array<int, int>>
     */
    private function spans(Document $document): array
    {
        $spans = [];
        foreach ((new NodeWalker($document))->all() as $node) {
            if (($node instanceof Strong || $node instanceof Emphasis) && $node->pos !== null && $node->pos->file === null) {
                $spans[$node::class][$node->pos->startOffset] = $node->pos->endOffset;
            }
        }

        return $spans;
    }
}

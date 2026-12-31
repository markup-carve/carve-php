<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Inline\Chars;
use function strlen;

/**
 * The fixes that write a bare `*` or `/`. Where that mark would not open or close, as next to a word character (C2-I-047,
 * C2-I-048), they write the braced form (C2-I-055). A fix that makes no span in either form is left out (C2-T-049).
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
     * The edits of a pass, in the braced form where the bare mark would not open or close.
     *
     * @param string $source
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     * @param array<int, true> $braced The starts of the edits whose bare mark made no span.
     *
     * @return list<\MarkupCarve\Carve\Cli\FixEdit>
     */
    public function spelled(string $source, array $edits, array $braced): array
    {
        return array_map(fn (FixEdit $edit): FixEdit => isset(self::SPANS[$edit->code])
            && (isset($braced[$edit->start]) || $this->isBesideWord($source, $edit))
            ? new FixEdit($edit->start, $edit->end, '{' . $edit->text . '}', $edit->code, $edit->site) : $edit, $edits);
    }

    /**
     * The edits of a pass that made no span at their place.
     *
     * @param \MarkupCarve\Carve\Cli\FixFindings $fixed
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     * @param \MarkupCarve\Carve\Cli\FixMap $map
     *
     * @return list<\MarkupCarve\Carve\Cli\FixEdit>
     */
    public function withoutSpan(FixFindings $fixed, array $edits, FixMap $map): array
    {
        $edits = $this->unsure($fixed->source, $edits, $map);
        if ($edits === []) {
            return [];
        }
        $spans = $this->spans($fixed->document());
        $spanless = [];
        foreach ($edits as $edit) {
            $start = $map->before($edit->start);
            $end = $start + strlen($edit->text);
            $found = $spans[self::SPANS[$edit->code]][$start] ?? null;
            // The range of a span takes in the attributes behind its last mark.
            if ($found === null || $found !== $this->attributesEnd($fixed->source, $end, $found)) {
                $spanless[] = $edit;
            }
        }

        return $spanless;
    }

    /**
     * The end of the attribute blocks from `$at` on, read up to `$limit`.
     */
    private function attributesEnd(string $source, int $at, int $limit): int
    {
        while ($at < $limit && $source[$at] === '{') {
            $after = AttributeParser::read($source, $at, $limit, new Attrs());
            if ($after <= $at) {
                break;
            }
            $at = $after;
        }

        return $at;
    }

    /**
     * The edits of a pass that can make no span.
     *
     * @param string $source The source after the pass.
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     * @param \MarkupCarve\Carve\Cli\FixMap $map
     *
     * @return list<\MarkupCarve\Carve\Cli\FixEdit>
     */
    public function unsure(string $source, array $edits, FixMap $map): array
    {
        return array_values(array_filter($this->written($edits), fn (FixEdit $edit): bool => !$this->isPlain($source, $edit, $map)));
    }

    /**
     * The starts of the edits that wrote a bare mark.
     *
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     *
     * @return array<int, true>
     */
    public function bare(array $edits): array
    {
        $bare = array_filter($edits, static fn (FixEdit $edit): bool => $edit->text[0] !== '{');

        return array_fill_keys(array_map(static fn (FixEdit $edit): int => $edit->start, $bare), true);
    }

    /**
     * The first byte of every edit that wrote the braced form.
     *
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    public function braced(array $edits): array
    {
        $braced = array_filter($edits, static fn (FixEdit $edit): bool => $edit->text[0] === '{');

        return array_map(static fn (FixEdit $edit): ByteRange => new ByteRange($edit->start, $edit->start + 1), array_values($braced));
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
     * Words between whitespace, or in the braced form also between words: these marks always make a span, so the tree is
     * not walked for them.
     */
    private function isPlain(string $source, FixEdit $edit, FixMap $map): bool
    {
        $start = $map->before($edit->start);
        $braced = $edit->text[0] === '{';
        $margin = $braced ? 2 : 1;
        if (!ctype_alnum(str_replace(' ', '', substr($edit->text, $margin, -$margin)))) {
            return false;
        }
        foreach ([Chars::before($source, $start), Chars::at($source, $start + strlen($edit->text))] as $char) {
            if (!Chars::isSpace($char) && !($braced && Chars::isWord($char))) {
                return false;
            }
        }

        return true;
    }

    private function isBesideWord(string $source, FixEdit $edit): bool
    {
        return Chars::isWord(Chars::before($source, $edit->start)) || Chars::isWord(Chars::at($source, $edit->end));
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

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\Text;

/**
 * The groups the lint round (C2-W-146) over a parsed tree would write as they already stand. The round passes the
 * read-back of the written source, so a group without a backslash is its own bare form and reads back, and only a lint
 * request can change it. A group whose spelling a pass of the first write already checked takes no further escape.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class RoundGroups
{
    /**
     * @var string
     */
    private const FENCE = '%\A(?:\{[^\n]*\n)*+[ ]*+[^\w\s\\{]{3,}[^\n]*%';

    /**
     * @var array<int, GroupRange>|null The groups of the first write.
     */
    private ?array $groups = null;

    /**
     * @var array<string, true> The spellings of the lossless passes that checked the lint escapes.
     */
    private array $passed = [];

    public function __construct(private readonly NodeRead $reader)
    {
    }

    /**
     * Keeps the groups of the first write; a write of a part of the tree comes later.
     *
     * @param array<int, GroupRange>|null $groups
     */
    public function written(?array $groups): void
    {
        $this->groups ??= $groups;
    }

    /**
     * Keeps the spelling a pass just gave a group.
     */
    public function passed(WriterState $w, bool $lead): void
    {
        $clean = $w->lost === [] && $w->lossLog === [] && !$w->blankFirst && !$w->refused() && !$w->exhausted();
        if ($clean && $w->lintChecked && !$w->plainKept) {
            $this->passed[$this->key(implode("\n", $w->lines), $lead)] = true;
        }
    }

    private function key(string $form, bool $lead): string
    {
        return ($lead ? 'f' : 'n') . $form;
    }

    /**
     * The groups with their place in `source`, or null where its blocks do not show it.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $read The read-back of the source.
     * @param string $source
     *
     * @return array<int, GroupRange>|null
     */
    public function ranges(Document $read, string $source): ?array
    {
        $ranges = [];
        $blocks = $this->reader->childList($read);
        $next = 0;
        $end = 0;
        foreach ($this->groups ?? [] as [$first, $last, , , $undecided]) {
            $stop = $this->reader->offsets($blocks[$last] ?? null)[1] ?? 0;
            $start = $end + strspn($source, "\n", $end);
            // Line feeds end the group before; a line one guard belongs to no group.
            if ($first !== $next || ($start === $end) !== ($first === 0) || $stop <= $start) {
                return null;
            }
            $end = $stop;
            $ranges[] = [$first, $last, $start, $end, $undecided];
            $next = $last + 1;
        }

        return $next === count($blocks) && substr($source, $end) === "\n" ? $ranges : null;
    }

    /**
     * The groups the round leaves as they are, by the index of their first block.
     *
     * @param array<int, GroupRange> $ranges
     * @param \MarkupCarve\Carve\Ast\Node\Document $read
     * @param string $source
     * @param list<int> $asked The offsets of the lint requests of the source.
     *
     * @return array<int, true>
     */
    public function settled(array $ranges, Document $read, string $source, array $asked): array
    {
        sort($asked);
        $settled = [];
        $at = 0;
        foreach ($ranges as [$first, $last, $start, $end]) {
            while (isset($asked[$at]) && $asked[$at] < $start) {
                $at++;
            }
            $form = substr($source, $start, $end - $start);
            $asks = isset($asked[$at]) && $asked[$at] < $end;
            if (isset($this->passed[$this->key($form, $first === 0)]) || (!$asks && $this->bareStands($read, $form, $first, $last))) {
                $settled[$first] = true;
            }
        }

        return $settled;
    }

    /**
     * Whether a group without a lint finding is its own bare form and takes no pair or caret escape.
     */
    private function bareStands(Document $read, string $form, int $first, int $last): bool
    {
        $type = $first === $last ? $read->children[$first]->type() : null;
        // The content of a code block takes no escape; its fence and the lines before it can.
        if ($type === NodeType::CodeBlock && preg_match(self::FENCE, $form, $fence) === 1) {
            $form = $fence[0];
        }
        if (str_contains($form, Atom::ESCAPE) || preg_match(TextLintEscapes::WRAPPED_PAIR, $form) === 1) {
            return false;
        }
        $table = $type === NodeType::Table;
        if (preg_match($table ? Position::TABLE_PAIR_PATTERN : Position::PAIR_PATTERN, $form) === 1) {
            $blocks = array_slice($this->reader->childList($read), $first, $last - $first + 1);
            if (Text::treePairOpeners($this->reader->document($blocks), []) !== []) {
                return false;
            }
        }

        return !str_contains($form, Atom::CARET . ' ');
    }
}

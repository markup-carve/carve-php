<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * The bare `[` in the texts of a group, and the text around each of them on its line.
 *
 * @internal
 */
final class BracketLines
{
    /**
     * @var int The first of the private use characters that stand for the nodes of a line.
     */
    private const FIRST_MARK = 0xE000;

    private const BRACKETS = Atom::OPEN . Atom::CLOSE;

    /**
     * @var string
     */
    private const WORDS = '/[\p{L}\p{N}]++(?: ++[\p{L}\p{N}]++)*+/u';

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private readonly array $leaves;

    /**
     * @var list<string>
     */
    private array $lines = [];

    /**
     * @var string The line that `addLeaf` is at.
     */
    private string $line = '';

    /**
     * @var list<list<\MarkupCarve\Carve\Writer\Check\Node>> The texts of each line.
     */
    private array $texts = [[]];

    /**
     * @var array<int, array{int, int, int}> The line of each text, its index there and its offset in the line.
     */
    private array $places = [];

    /**
     * @var array<string, string>
     */
    private array $marks = [];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function __construct(private readonly WriterState $w, array $group)
    {
        $this->leaves = Round::leafBlocks($group);
        foreach ($this->leaves as $leaf) {
            $this->addLeaf($leaf);
        }
    }

    private function addLeaf(Node $leaf): void
    {
        $pending = $this->inside($leaf, '');
        while (($item = array_pop($pending)) !== null) {
            if (is_string($item)) {
                $this->append($item);
            } elseif ($item->kind === NodeType::Text) {
                $line = count($this->lines);
                $this->places[spl_object_id($item)] = [$line, count($this->texts[$line]), strlen($this->line)];
                $this->texts[$line][] = $item;
                $this->append($item->value ?? '');
            } else {
                if ($item->kind === NodeType::SoftBreak || $item->kind === NodeType::HardBreak) {
                    $this->endLine();
                }
                $mark = $this->mark($item);
                $this->append($mark);
                array_push($pending, ...$this->inside($item, $mark));
            }
        }
        $this->endLine();
    }

    /**
     * The children of `$node` with its mark behind each slot, the last one first.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node|string>
     */
    private function inside(Node $node, string $mark): array
    {
        $inside = [];
        foreach ($node->slotLists() as $children) {
            array_push($inside, ...$children);
            $inside[] = $mark;
        }

        return array_reverse($inside);
    }

    private function mark(Node $node): string
    {
        return $this->marks[$node->type . ($node->field('attrs') === null ? '' : Atom::OPEN)]
            ??= (string)mb_chr(self::FIRST_MARK + count($this->marks), 'UTF-8');
    }

    private function append(string $text): void
    {
        $this->line .= $text;
    }

    private function endLine(): void
    {
        $this->lines[] = $this->line;
        $this->line = '';
        $this->texts[] = [];
    }

    /**
     * What stands between a bracket and the ones next to it on its line, with words as one letter.
     */
    public function look(Escape $bracket): string
    {
        $place = $this->places[spl_object_id($bracket->node)] ?? null;
        if ($place === null) {
            return '';
        }
        [$line, , $start] = $place;
        $value = $this->lines[$line];
        $here = $start + $bracket->at;
        $before = $here === 0 ? false : strrpos($value, Atom::OPEN, $here - 1 - strlen($value));
        $from = $before === false ? 0 : $before + 1;
        $next = strpos($value, Atom::OPEN, $here + 1);
        $around = substr($value, $from, $here - $from) . "\n" . substr($value, $here, ($next === false ? strlen($value) : $next) - $here);

        return (string)preg_replace(self::WORDS, 'a', $around);
    }

    /**
     * The bare brackets behind `$start` on its line, up to one of `$stops`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Escape $start
     * @param array<int, array<int, true>> $stops The offsets by the id of their text.
     *
     * @return iterable<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function behind(Escape $start, array $stops): iterable
    {
        [$line, $index] = $this->places[spl_object_id($start->node)] ?? [0, PHP_INT_MAX];
        $from = $start->at + 1;
        $texts = $this->texts[$line];
        for ($count = count($texts); $index < $count; $index++) {
            $value = $texts[$index]->value ?? '';
            $ends = $stops[spl_object_id($texts[$index])] ?? [];
            for ($at = strpos($value, Atom::OPEN, $from); $at !== false; $at = strpos($value, Atom::OPEN, $at + 1)) {
                if (isset($ends[$at])) {
                    return;
                }
                if ($this->isBare($texts[$index], $at)) {
                    yield new Escape($texts[$index], $at);
                }
            }
            $from = 0;
        }
    }

    private function isBare(Node $text, int $at): bool
    {
        return ($this->w->escapesOf($text)[$this->w->firstEscapeFrom($text, $at)] ?? null) !== $at;
    }

    /**
     * C2-I-118, C2-W-088: past the depth cap the reader opens nothing, and the parse names no bracket for what it lost.
     * The bare `[` of each leaf block whose bare brackets nest that deep.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function pastCap(): array
    {
        $found = [];
        foreach ($this->leaves as $leaf) {
            $openers = [];
            $open = 0;
            $deepest = 0;
            foreach (Compare::textsBelow($leaf) as $text) {
                $value = $text->value ?? '';
                $length = strlen($value);
                for ($at = strcspn($value, self::BRACKETS); $at < $length; $at += 1 + strcspn($value, self::BRACKETS, $at + 1)) {
                    if (!$this->isBare($text, $at)) {
                        continue;
                    }
                    if ($value[$at] === Atom::CLOSE) {
                        $open = max(0, $open - 1);
                    } else {
                        $openers[] = new Escape($text, $at);
                        $deepest = max($deepest, ++$open);
                    }
                }
            }
            if ($deepest >= Tables::INLINE_DEPTH) {
                array_push($found, ...$openers);
            }
        }

        return $found;
    }
}

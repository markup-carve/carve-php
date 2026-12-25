<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-125 case eight, C2-I-089: the bracket escapes of a leaf in which a text `^[` keeps the caret pair of a collapsed
 * reference ordinary. The key of that reference spells its caret, so only the text around it can take a backslash.
 *
 * The leaf is read with the bracket stack of C2-I-089, and the escapes replace the ones its texts have.
 *
 * @internal
 */
final class NoteForm
{
    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public array $escapes = [];

    /**
     * @var list<bool> For each open bracket, whether it is the one of a `^[` that stays bare.
     */
    private array $open = [];

    /**
     * @var array<int, array<int, true>> The brackets that stay bare, by text and offset.
     */
    private array $bare = [];

    public readonly int $kept;

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children The inlines of the leaf.
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $bare The brackets that stay bare.
     */
    public function __construct(private readonly array $children, array $bare)
    {
        $this->kept = count($bare);
        foreach ($bare as $note) {
            $this->bare[spl_object_id($note->node)][$note->at] = true;
        }
        $this->read();
    }

    /**
     * The texts whose bracket escapes the form decides anew.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function texts(): array
    {
        return array_values(array_filter($this->children, static fn (Node $child): bool => $child->kind === NodeType::Text));
    }

    private function read(): void
    {
        foreach ($this->children as $index => $child) {
            if ($child->kind !== NodeType::Text) {
                continue;
            }
            $value = $child->value ?? '';
            for ($at = strcspn($value, '[]'), $n = strlen($value); $at < $n; $at += 1 + strcspn($value, '[]', $at + 1)) {
                if ($value[$at] === Atom::OPEN) {
                    $this->push($child, $value, $at);
                } else {
                    $this->close($child, $value, $at, $this->children[$index + 1] ?? null);
                }
            }
        }
    }

    private function push(Node $text, string $value, int $at): void
    {
        $stays = isset($this->bare[spl_object_id($text)][$at]);
        // C2-W-088: the opener of a kind is the first character of each run.
        if ($stays || ($at > 0 && $value[$at - 1] === Atom::OPEN)) {
            $this->open[] = $stays;
        } else {
            $this->escapes[] = new Escape($text, $at);
        }
    }

    private function close(Node $text, string $value, int $at, ?Node $next): void
    {
        if ($this->open === []) {
            return;
        }
        $isNote = $this->open[array_key_last($this->open)];
        if (!$isNote) {
            array_pop($this->open);
        }
        if ($isNote || $this->takesNext($value, $at, $next)) {
            $this->escapes[] = new Escape($text, $at);
        }
    }

    /**
     * Whether a bracket pair that ends at `$at` would take what follows as its tail, label or attributes.
     */
    private function takesNext(string $value, int $at, ?Node $next): bool
    {
        if ($at + 1 < strlen($value)) {
            return str_contains('([{', $value[$at + 1]);
        }

        return $next !== null && isset(Position::BRACKETED[$next->type]);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * The source units of one inline leaf, with the node and offset that wrote each unit.
 * Mirrors the Leaf model in carve-js write-plan-model.ts.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class PlanLeaf
{
    /**
     * @var int
     */
    public const TEXT = 0;

    /**
     * @var int
     */
    public const ESCAPE = 1;

    /**
     * @var int
     */
    public const OPEN = 2;

    /**
     * @var int
     */
    public const CLOSE = 3;

    /**
     * @var int
     */
    public const ATOM = 4;

    /**
     * @var string
     */
    public const LINE_COMMENT = 'line';

    /**
     * @var string
     */
    public const BRACED_COMMENT = Position::COMMENT_FORM;

    public PlanVector $codes;

    public PlanVector $kinds;

    public PlanStringVector $owners;

    public PlanStringVector $ownerTypes;

    public PlanStringVector $ownerForms;

    /**
     * The nodes whose fields the checks read back, by path.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public array $nodes = [];

    public PlanVector $offsets;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read Reads the fields of the nodes kept in `$nodes`.
     */
    public function __construct(public readonly NodeRead $read)
    {
        $this->codes = new PlanVector('u16');
        $this->kinds = new PlanVector('u8');
        $this->owners = new PlanStringVector();
        $this->ownerTypes = new PlanStringVector();
        $this->ownerForms = new PlanStringVector();
        $this->offsets = new PlanVector('i32');
    }

    public ?string $undecided = null;

    /**
     * @var array<int, string>
     */
    public array $respell = [];

    public int $cursor = 0;

    public int $where = 0;

    /**
     * @var array<int, bool>|null
     */
    public ?array $opaque = null;

    public int $angleFailEnd = -1;

    public int $braceFailEnd = -1;

    public bool $inCell = false;

    public bool $inTitle = false;

    public bool $inLine = false;

    public int $lastAtomTick = -1;

    /**
     * @var array<int, int>|null
     */
    public ?array $ticks = null;

    /**
     * @var array<int, int>|null
     */
    public ?array $closes = null;

    /**
     * @var array<int, int>|null
     */
    public ?array $opens = null;

    public int $lastBracket = -1;

    /**
     * @var array<int, int>
     */
    public array $extensions = [];

    public bool $textMark = false;

    public bool $textOpener = false;

    public bool $hasLineComment = false;

    public int $openDepth = 0;

    public int $openBrackets = 0;

    public int $openBraces = 0;

    /**
     * @var array<int, string>
     */
    public array $lostValues = [];

    /**
     * @var array<int, bool>|null
     */
    private ?array $notes = null;

    public function undecide(string $why): void
    {
        if ($this->undecided !== null) {
            return;
        }
        $this->undecided = $why;
        $this->where = $this->cursor;
    }

    /**
     * @param int $code
     * @param int $kind
     * @param string $owner Path of the node that wrote this unit.
     * @param \MarkupCarve\Carve\Ast\NodeType|null $ownerType
     * @param string|null $ownerForm
     * @param int $offset
     */
    public function push(
        int $code,
        int $kind,
        string $owner,
        int $offset = -1,
        ?NodeType $ownerType = null,
        ?string $ownerForm = null,
    ): void {
        $last = count($this->kinds) - 1;
        $read = $kind === self::OPEN || $kind === self::CLOSE
            || ($kind === self::TEXT && ($this->kinds[$last] ?? null) !== self::ESCAPE);
        if ($read) {
            if ($code === Atom::OPEN_CODE) {
                $this->openBrackets++;
            } elseif ($code === Atom::CLOSE_CODE && $this->openBrackets > 0) {
                $this->openBrackets--;
            } elseif ($code === Marks::LBRACE_CODE) {
                $this->openBraces++;
            } elseif ($code === Marks::RBRACE_CODE && $this->openBraces > 0) {
                $this->openBraces--;
            }
        }
        if ($code === Atom::TICK_CODE && $kind === self::ATOM) {
            $this->lastAtomTick = count($this->codes);
        }
        if ($code === Atom::CLOSE_CODE) {
            $this->lastBracket = count($this->codes);
        }
        $this->codes[] = $code;
        $this->kinds[] = $kind;
        $this->owners[] = $owner;
        $this->ownerTypes[] = $ownerType->value ?? '';
        $this->ownerForms[] = $ownerForm ?? '';
        $this->offsets[] = $offset;
    }

    public function pushString(string $value, int $kind, string $owner, ?NodeType $ownerType, ?string $ownerForm = null): void
    {
        for ($at = 0, $length = strlen($value); $at < $length; $at++) {
            $code = Chars::at($value, $at);
            $this->pushCodePoint($code, $kind, $owner, -1, $ownerType, $ownerForm);
            $at += Chars::len($value, $at) - 1;
        }
    }

    /**
     * @param string $value
     * @param string $owner
     * @param array<int, true> $escapes
     */
    public function pushText(string $value, string $owner, array $escapes = []): void
    {
        for ($at = 0, $length = strlen($value); $at < $length; $at++) {
            if (isset($escapes[$at])) {
                $this->push(Atom::ESCAPE_CODE, self::ESCAPE, $owner, $at, NodeType::Text);
            }
            $code = Chars::at($value, $at);
            $this->pushCodePoint($code, self::TEXT, $owner, $at, NodeType::Text);
            $at += Chars::len($value, $at) - 1;
        }
    }

    private function pushCodePoint(
        int $code,
        int $kind,
        string $owner,
        int $offset,
        ?NodeType $ownerType,
        ?string $ownerForm = null,
    ): void {
        if ($code <= 0xFFFF) {
            $this->push($code, $kind, $owner, $offset, $ownerType, $ownerForm);

            return;
        }
        $part = $code - 0x10000;
        $this->push(0xD800 + ($part >> 10), $kind, $owner, $offset, $ownerType, $ownerForm);
        $this->push(0xDC00 + ($part & 0x3FF), $kind, $owner, $offset, $ownerType, $ownerForm);
    }

    public function inNote(int $at): bool
    {
        if ($this->notes === null) {
            $this->notes = [];
            $depth = 0;
            foreach ($this->codes as $unit => $code) {
                $note = $this->ownerIs($unit, NodeType::InlineFootnote);
                if ($note && $this->kinds[$unit] === self::CLOSE) {
                    $depth--;
                }
                $this->notes[$unit] = $depth > 0;
                if ($note && $this->kinds[$unit] === self::OPEN && $code === Atom::OPEN_CODE) {
                    $depth++;
                }
            }
        }

        return $this->notes[$at] ?? false;
    }

    /**
     * The node that wrote unit `$unit`, where the planner kept it (smart punctuation and math).
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    public function nodeAt(int $unit): ?Node
    {
        $owner = $this->owners[$unit] ?? null;

        return $owner === null ? null : $this->nodes[$owner] ?? null;
    }

    /**
     * The kind of the node that wrote unit `$unit`; null for units no node wrote and past the end.
     */
    public function ownerType(int $unit): ?NodeType
    {
        $type = $this->ownerTypes[$unit] ?? '';

        return $type === '' ? null : NodeType::from($type);
    }

    public function ownerIs(int $unit, NodeType $type): bool
    {
        return ($this->ownerTypes[$unit] ?? '') === $type->value;
    }

    /**
     * Whether unit `$unit` belongs to a comment written in `$form` (`self::LINE_COMMENT`, `self::BRACED_COMMENT`).
     */
    public function commentIs(int $unit, string $form): bool
    {
        return $this->ownerIs($unit, NodeType::Comment) && ($this->ownerForms[$unit] ?? '') === $form;
    }

    public function trimText(int $from): void
    {
        $end = count($this->codes);
        while ($end > $from) {
            $last = $end - 1;
            if ($this->kinds[$last] !== self::TEXT || ($this->codes[$last] !== 32 && $this->codes[$last] !== 9)) {
                break;
            }
            $this->trimLast();
            $end--;
        }
    }

    public function trimLast(): void
    {
        $this->codes->pop();
        $this->kinds->pop();
        $this->owners->pop();
        $this->ownerTypes->pop();
        $this->ownerForms->pop();
        $this->offsets->pop();
        $this->notes = null;
    }

    /**
     * Convert a reader's UTF-8 byte offset to the number of UTF-16 units in the written prefix.
     */
    public function prefixUnits(string $text, int $bytes): int
    {
        return intdiv(strlen(mb_convert_encoding(substr($text, 0, $bytes), 'UTF-16LE', 'UTF-8')), 2);
    }

    public function text(int $from = 0, ?int $to = null): string
    {
        $length = ($to ?? count($this->codes)) - $from;
        if ($length <= 0) {
            return '';
        }

        return mb_convert_encoding($this->codes->raw($from, $length), 'UTF-8', 'UTF-16LE');
    }
}

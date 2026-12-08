<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Block\TypedPositions;
use MarkupCarve\Carve\Node;

/**
 * Builds the inline nodes of a typed parse that resolution never touches as readonly nodes, with no engine node to
 * freeze: plain texts, line breaks, code spans and formatting around a single text, all without attributes.
 *
 * Only for a parse without claim scope and without byte repair: those positions and values are settled later.
 *
 * @internal
 */
final readonly class TypedTexts
{
    /**
     * The formatting kinds `wrapper()` builds, by schema type.
     *
     * @var array<string, true>
     */
    public const WRAPPERS = [
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
        'span' => true,
        'small_caps' => true,
    ];

    public function __construct(private ?TypedPositions $positions)
    {
    }

    /**
     * @param string $value
     * @param int $start Source offset, or -1 for a text with no position (C2-A-158).
     * @param int $end
     */
    public function text(string $value, int $start, int $end): Text
    {
        // Positional, and the position inline: this runs once per text of the document.
        return new Text($value, null, null, $start < 0 || $this->positions === null
            ? null : $this->positions->typedPosition($start, $end));
    }

    public function lineBreak(bool $hard, int $start, int $end): SoftBreak|HardBreak
    {
        $pos = $this->position($start, $end);

        return $hard ? new HardBreak(null, null, $pos) : new SoftBreak(null, null, $pos);
    }

    /**
     * The readonly form of a scanned code span with no field but its value (no attributes, no language).
     */
    public function code(Node $node): ?Code
    {
        $value = $node->f['value'] ?? null;

        return $node->type !== 'code' || !is_string($value) || count($node->f) !== 1
            ? null : new Code($value, null, null, $this->position($node->start, $node->end));
    }

    /**
     * Whether `wrapper()` builds the formatting kind of a scanned node with no field set (no attributes, no language).
     */
    public function wraps(Node $node): bool
    {
        return $node->f === [] && isset(self::WRAPPERS[$node->type]);
    }

    /**
     * @param string $type A key of `WRAPPERS`.
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param int $start
     * @param int $end
     *
     * @throws \LogicException
     */
    public function wrapper(string $type, array $children, int $start, int $end): InlineContent
    {
        $pos = $this->position($start, $end);

        // Matched on the type string: a match on enum cases compares them one by one.
        return match ($type) {
            'emphasis' => new Emphasis($children, null, null, $pos),
            'strong' => new Strong($children, null, null, $pos),
            'underline' => new Underline($children, null, null, $pos),
            'strike' => new Strike($children, null, null, $pos),
            'highlight' => new Highlight($children, null, null, $pos),
            'superscript' => new Superscript($children, null, null, $pos),
            'subscript' => new Subscript($children, null, null, $pos),
            'insert' => new Insert($children, null, null, $pos),
            'delete' => new Delete($children, null, null, $pos),
            'span' => new Span($children, null, null, $pos),
            'small_caps' => new SmallCaps($children, null, null, $pos),
            default => throw new LogicException('Not a formatting kind: ' . $type),
        };
    }

    /**
     * The readonly form of a cell's single code span or formatting around one text (`InlineRunner::singleToken()`).
     *
     * @throws \LogicException
     */
    public function single(Node $node): InlineContent
    {
        $code = $this->code($node);
        if ($code !== null) {
            return $code;
        }
        $text = $node->children[0] ?? null;
        $inner = $text?->f['value'] ?? null;
        if ($text === null || !is_string($inner)) {
            throw new LogicException('A single formatting token holds one text');
        }

        return $this->wrapper($node->type, [$this->text($inner, $text->start, $text->end)], $node->start, $node->end);
    }

    private function position(int $start, int $end): ?Position
    {
        return $start < 0 || $this->positions === null ? null : $this->positions->typedPosition($start, $end);
    }
}

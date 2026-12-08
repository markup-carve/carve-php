<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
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
 * freeze: plain texts, line breaks, code spans, autolinks, and formatting or inline links around a single text, all
 * without attributes.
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
     * The readonly form of a scanned code span or autolink with no field but its value or target (no attributes, no
     * language); null for any other node.
     */
    public function leaf(Node $node): Code|Autolink|null
    {
        $f = $node->f;
        $value = $f['value'] ?? $f['href'] ?? null;
        if (!is_string($value) || count($f) !== 1) {
            return null;
        }

        return match ($node->type) {
            'code' => new Code($value, null, null, $this->position($node->start, $node->end)),
            'autolink' => isset($f['href']) ? new Autolink($value, null, null, null, $this->position($node->start, $node->end)) : null,
            default => null,
        };
    }

    /**
     * Whether `wrapper()` builds a scanned node: a formatting kind with no field set, or an inline link with no field
     * but its target and title (no reference, no attributes, no language).
     */
    public function wraps(Node $node): bool
    {
        if ($node->type === 'link') {
            return is_string($node->f['href'] ?? null) && count($node->f) === (isset($node->f['tooltip']) ? 2 : 1);
        }

        return $node->f === [] && isset(self::WRAPPERS[$node->type]);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node A node `wraps()` accepts.
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @throws \LogicException
     */
    public function wrapper(Node $node, array $children): InlineContent
    {
        $pos = $this->position($node->start, $node->end);
        if ($node->type === 'link') {
            return $this->link($node, $children, $pos);
        }

        // Matched on the type string: a match on enum cases compares them one by one.
        return match ($node->type) {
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
            default => throw new LogicException('Not a formatting kind: ' . $node->type),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param \MarkupCarve\Carve\Ast\Value\Position|null $pos
     *
     * @throws \LogicException
     */
    private function link(Node $node, array $children, ?Position $pos): Link
    {
        $href = $node->f['href'] ?? null;
        $tooltip = $node->f['tooltip'] ?? null;
        if (!is_string($href)) {
            throw new LogicException('An inline link holds its target');
        }

        return new Link($children, $href, is_string($tooltip) ? $tooltip : null, null, null, null, null, null, $pos);
    }

    /**
     * The readonly form of a cell's single code span or formatting around one text (`InlineRunner::singleToken()`).
     *
     * @throws \LogicException
     */
    public function single(Node $node): InlineContent
    {
        $code = $this->leaf($node);
        if ($code !== null) {
            return $code;
        }
        $text = $node->children[0] ?? null;
        $inner = $text?->f['value'] ?? null;
        if ($text === null || !is_string($inner)) {
            throw new LogicException('A single formatting token holds one text');
        }

        return $this->wrapper($node, [$this->text($inner, $text->start, $text->end)]);
    }

    private function position(int $start, int $end): ?Position
    {
        return $start < 0 || $this->positions === null ? null : $this->positions->typedPosition($start, $end);
    }
}

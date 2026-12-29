<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Inline\Chars;
use WeakMap;
use function count;
use function strlen;

/**
 * The comment closers behind the texts of a span. Each text and each span is searched once, so that many openers cost no
 * more than one.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class CommentClosers
{
    private const CLOSER = Marks::COMMENT . Marks::RBRACE;

    /**
     * The fields of a node that its source does not spell.
     *
     * @var array<string, true>
     */
    private const UNWRITTEN = ['id' => true, 'data' => true, 'metadata' => true, 'pos' => true, 'segments' => true];

    /**
     * The fields that a definition gives, or that the raw text of a citation group spells.
     *
     * @var array<class-string, array<string, true>>
     */
    private const RESOLVED = [
        Abbreviation::class => ['expansion' => true],
        Citation::class => ['prefix' => true, 'locator' => true, 'suffix' => true],
        Xref::class => ['href' => true],
    ];

    private string $text = '';

    private string $path = '';

    /**
     * The offset of the last closer in the text, past its end where a node behind the text holds one, or -1.
     */
    private int $last = -1;

    /**
     * @var array<string, int> The index of the last child that holds a closer, or -1, by the path of the span.
     */
    private array $lastChildren = [];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, bool> Whether a node holds a closer. Nested spans read the same nodes.
     */
    private WeakMap $holders;

    /**
     * @var array<string, \MarkupCarve\Carve\Writer\LeafComments> By the path of the list.
     */
    private array $leaves = [];

    private readonly NodeRead $read;

    public function __construct()
    {
        $this->holders = new WeakMap();
        $this->read = new NodeRead();
    }

    /**
     * C2-I-043, C2-I-050: whether the `{%` at `$i` of `$value` opens a comment that ends in the text or in a node behind it.
     *
     * @param string $value
     * @param int $i
     * @param string $path The path of the text.
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children The children of the span.
     * @param int $behind The index of the child behind the text.
     */
    public function follow(string $value, int $i, string $path, array $children, int $behind): bool
    {
        if ($this->text !== $value || $this->path !== $path) {
            $this->text = $value;
            $this->path = $path;
            $span = substr($path, 0, (int)strrpos($path, '/'));
            $this->lastChildren[$span] ??= $this->lastHolder($children);
            $inText = strrpos($value, self::CLOSER);
            $this->last = $this->lastChildren[$span] >= $behind ? PHP_INT_MAX : ($inText === false ? -1 : $inText);
        }
        $start = $i + 2;

        return $this->last >= $start && ($start >= strlen($value) || !Chars::isGlue(Chars::at($value, $start)));
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes The nodes of a leaf.
     * @param string $path The path of one of them.
     */
    public function leaf(array $nodes, string $path): LeafComments
    {
        $list = substr($path, 0, (int)strrpos($path, '/'));

        return $this->leaves[$list] ??= new LeafComments($nodes, $list);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    private function lastHolder(array $children): int
    {
        for ($k = count($children) - 1; $k >= 0; $k--) {
            if ($this->holds($children[$k])) {
                return $k;
            }
        }

        return -1;
    }

    /**
     * The body of a comment is raw, so a closer counts wherever a node holds it.
     */
    private function holds(Node $node): bool
    {
        return $this->holders[$node] ??= ($node instanceof Comment && $node->form === CommentForm::Braced)
            || str_contains(BraceBlock::of($node), self::CLOSER)
            || $this->holdsIn(self::writtenFields($this->read, $node));
    }

    /**
     * @return array<DecodedValue>
     */
    public static function writtenFields(NodeRead $read, Node $node): array
    {
        $fields = $read->fields($node);
        $target = isset($fields['refForm']) ? ['href' => true, 'src' => true] : [];

        return array_diff_key($fields, self::UNWRITTEN, self::RESOLVED[$node::class] ?? [], $target);
    }

    /**
     * @param array<DecodedValue> $values
     */
    private function holdsIn(array $values): bool
    {
        foreach ($values as $value) {
            $holds = match (true) {
                is_string($value) => str_contains($value, self::CLOSER),
                is_array($value) => $this->holdsIn($value),
                $value instanceof Node => $this->holds($value),
                default => false,
            };
            if ($holds) {
                return true;
            }
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\BlockExtensionPayloadItem;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\CodeCallouts;
use function count;

/**
 * `CodeCallouts::bundle()`: a code block whose lines end in `<n>` becomes `carve.codeCallouts.code`, and a following
 * paragraph of `<n> text` lines `carve.codeCallouts.list` (C2-X-053, C2-X-054).
 *
 * @internal
 */
final readonly class CodeCalloutsTransform implements BuildsFallbacks
{
    /**
     * @var string
     */
    private const MARKER = '/<(\d+)>[ \t]*$/';

    /**
     * @var string
     */
    private const ITEM = '/^<(\d+)> /';

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    private ViewEdit $edit;

    public function __construct(private CoreFallback $fallback = new CoreFallback())
    {
        $this->edit = new ViewEdit();
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self($fallback);
    }

    public function transform(Document $view): Document
    {
        $view = (new ChildListRewriter($this->bound(...), [ChildSlot::Fallback]))->document($view);
        $view = $this->edit->declared($view, CodeCallouts::CODE);

        return $this->edit->declared($view, CodeCallouts::LIST, ['lines']);
    }

    /**
     * Each code block with a marker becomes its callout node, and a callout list right after it its list node.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function bound(array $nodes): array
    {
        $out = [];
        $count = count($nodes);
        for ($i = 0; $i < $count; $i++) {
            $node = $nodes[$i];
            if (!$node instanceof CodeBlock || !$this->hasMarker($node->value)) {
                $out[] = $node;

                continue;
            }
            $out[] = $this->codeNode($node);
            $next = $nodes[$i + 1] ?? null;
            if ($next instanceof Paragraph && $this->isList($next)) {
                $out[] = $this->listNode($next);
                $i++;
            }
        }

        return $out;
    }

    private function hasMarker(string $value): bool
    {
        foreach (explode("\n", $value) as $line) {
            if (preg_match(self::MARKER, $line) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isList(Paragraph $node): bool
    {
        if ($node->role !== null || $node->caption !== null) {
            return false;
        }
        $starts = true;
        $lines = 0;
        foreach ($node->children as $child) {
            if ($child instanceof SoftBreak) {
                $starts = true;

                continue;
            }
            if ($starts && (!$child instanceof Text || preg_match(self::ITEM, $child->value) !== 1)) {
                return false;
            }
            $lines += $starts ? 1 : 0;
            $starts = false;
        }

        return $lines > 0;
    }

    private function codeNode(CodeBlock $block): BlockExtension
    {
        return new BlockExtension(
            [],
            CodeCallouts::CODE,
            $this->fallback->of([$block->withAttrs(null)->withLang(null)->withDir(null)], BlockContent::class),
            '1',
            props: $block->syntax === null ? null : new JsonValue(json_encode(['language' => $block->syntax], self::JSON)),
            payload: [new BlockExtensionPayloadItem('text/plain', new JsonValue(json_encode($block->value, self::JSON)))],
            attrs: $block->attrs,
            pos: $block->pos,
            dir: $block->dir,
            lang: $block->lang,
        );
    }

    private function listNode(Paragraph $paragraph): BlockExtension
    {
        $lines = [];
        foreach ($this->edit->copies($paragraph->children) as $child) {
            $lines[] = $child instanceof Node ? $child : throw new LogicException('A paragraph holds a value that is no node');
        }

        return new BlockExtension(
            [],
            CodeCallouts::LIST,
            $this->fallback->of($this->edit->copies([$paragraph->withAttrs(null)->withLang(null)->withDir(null)]), BlockContent::class),
            '1',
            slots: new NodeSlots(['lines' => $lines]),
            attrs: $paragraph->attrs,
            pos: $paragraph->pos,
            dir: $paragraph->dir,
            lang: $paragraph->lang,
        );
    }
}

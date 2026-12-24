<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\SemanticSpan;
use MarkupCarve\Carve\Extension\ViewTransform;
use MarkupCarve\Carve\Html\AttrValuePolicy;
use MarkupCarve\Carve\Html\Typed\TypedExtensionView;
use function in_array;

/**
 * C2-X-022: the core content a transform puts in a fallback. Each extension node in it becomes the core nodes that render
 * as the node does without a renderer: its fallback, or the span of an unqualified one (C2-A-124), with its attributes.
 *
 * @internal
 */
final readonly class CoreFallback
{
    /**
     * @var list<string>
     */
    private array $semanticKeys;

    private ChildListRewriter $rewriter;

    private TypedExtensionView $extensions;

    private ViewEdit $edit;

    /**
     * @param list<string>|null $semanticKeys The span keys that the render writes as elements, null for all of `SemanticSpan`.
     * @param bool $stripsStyle Whether the render drops an authored `style`.
     */
    public function __construct(?array $semanticKeys = null, private bool $stripsStyle = false)
    {
        $this->semanticKeys = $semanticKeys ?? array_column(SemanticSpan::KEYS, 0);
        $this->rewriter = new ChildListRewriter($this->lowered(...));
        $this->extensions = new TypedExtensionView([]);
        $this->edit = new ViewEdit();
    }

    /**
     * The transform as the render with these options runs it.
     */
    public function inRender(ViewTransform $transform, EngineOptions $options): ViewTransform
    {
        return $transform instanceof BuildsFallbacks
            ? $transform->withFallback(new self(array_column($options->semanticKeys, 0), $options->stripAuthoredStyle))
            : $transform;
    }

    /**
     * One extension node as core content, which may be none. Its own lists must be core content already.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function ofExtension(InlineExtension $node): array
    {
        return $this->edit->inlines($this->inline($node));
    }

    /**
     * A copy of a snippet's extension node as core content (C2-N-091): a node claimed from an inline source is the span
     * that source gives when it stands in the fallback itself (`CopiedClaim`), any other is `ofExtension()`.
     *
     * @param \MarkupCarve\Carve\Ast\Node\InlineExtension $copy
     * @param list<\MarkupCarve\Carve\Ast\InlineContent>|null $read What `CopiedClaim::read()` gives for the node, as the copy holds it.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function ofCopy(InlineExtension $copy, ?array $read): array
    {
        $source = $copy->source;
        if ($source === null || !str_contains($copy->name, '.')) {
            return $this->ofExtension($copy);
        }
        $children = $this->of($read ?? (new CopiedClaim())->typed($copy), InlineContent::class);
        // One that was written empty keeps its span. One whose content the claim dropped does not.
        if ($children === [] && $source->body !== '') {
            return $this->ofExtension($copy);
        }

        $classes = ['ext-' . $source->name, ...$copy->attrs->classes ?? []];
        // The span its source gives reads a semantic key such as `abbr`, so the pairs stay as they are.
        $attrs = $copy->attrs?->withClasses($classes) ?? new Attributes(classes: $classes);

        return [new Span($children, attrs: $attrs, pos: $copy->pos, dir: $copy->dir, lang: $copy->lang)];
    }

    /**
     * A parent that held content stays with its attributes: a paragraph without visible children is not written.
     *
     * @template T of object
     *
     * @param list<T> $lowered What a list that held an extension node became.
     *
     * @return list<T|\MarkupCarve\Carve\Ast\Node\Text>
     */
    public function visible(array $lowered): array
    {
        foreach ($lowered as $node) {
            if (!$node instanceof Comment && !$node instanceof SoftBreak && !$node instanceof HardBreak) {
                return $lowered;
            }
        }

        return [...$lowered, new Text('')];
    }

    /**
     * The nodes as core content; the same list where it holds no extension node.
     *
     * @template T of \MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent
     *
     * @param list<T> $nodes
     * @param class-string<T> $role
     *
     * @return list<T>
     */
    public function of(array $nodes, string $role): array
    {
        return $this->rewriter->list($nodes, ChildSlot::Fallback, $role);
    }

    /**
     * The view with every fallback in it as core content.
     */
    public function document(Document $view): Document
    {
        return (new ChildListRewriter($this->fallbackList(...)))->document($view);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function fallbackList(array $items, ChildSlot $slot): array
    {
        return $slot === ChildSlot::Fallback ? $this->rewriter->list($items, $slot, Node::class) : $items;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function lowered(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            array_push($out, ...match (true) {
                $item instanceof InlineExtension => $this->inline($item),
                $item instanceof BlockExtension => $this->block($item),
                $item instanceof ListNode => [$this->list($item)],
                default => [$item],
            });
        }

        return $this->holds($items, InlineExtension::class) ? $this->visible($out) : $out;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param class-string<\MarkupCarve\Carve\Ast\Node> $type
     */
    private function holds(array $nodes, string $type): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function inline(InlineExtension $node): array
    {
        $attrs = $node->attrs;
        if (!str_contains($node->name, '.')) {
            $classes = ['ext-' . $node->name, ...$attrs->classes ?? []];
            $attrs = $attrs === null ? new Attributes(classes: $classes) : $attrs->withClasses($classes);

            return [$this->span($node, $this->edit->nodes($node->children), $attrs)];
        }
        $content = $this->lowered($this->edit->nodes($node->fallback ?? $node->children));

        // A span that carries only reserved keys stays: the renderer reports them there (C2-H-116).
        $carries = $node->lang !== null || $node->dir !== null || $this->isWritten($attrs) || $this->reserved($attrs) !== [];

        return $carries ? [$this->span($node, $content, $attrs)] : $content;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $content
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     */
    private function span(InlineExtension $node, array $content, ?Attributes $attrs): Span
    {
        $pairs = $attrs?->keyValues;
        if ($attrs !== null && $pairs !== null) {
            $attrs = $attrs->withKeyValues(array_map($this->plainPair(...), $pairs));
        }

        return new Span(
            $this->edit->inlines($content),
            attrs: $attrs,
            pos: $node->pos,
            dir: $node->dir,
            lang: $node->lang,
        );
    }

    /**
     * C2-H-075: a span reads a semantic key such as `abbr` as an element. The key is case-sensitive and an HTML attribute
     * name is not, so the uppercase key stays the attribute it is on an extension.
     *
     * @param array{0: string, 1: string} $pair
     *
     * @return array{0: string, 1: string}
     */
    private function plainPair(array $pair): array
    {
        return in_array($pair[0], $this->semanticKeys, true) ? [strtoupper($pair[0]), $pair[1]] : $pair;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function block(BlockExtension $node): array
    {
        $fence = $this->extensions->captionedFence($node);
        if ($fence !== null) {
            // C2-X-082: the figure of a claimed fence takes the attributes of the node.
            return [
                $fence->withAttrs($node->attrs)->withPos($node->pos)
                ->withLang($node->lang ?? $fence->lang)->withDir($node->dir ?? $fence->dir),
            ];
        }
        $content = $this->lowered($this->edit->nodes($node->fallback));
        if ($node->lang === null && $node->dir === null && !$this->isWritten($node->attrs)) {
            return $this->reporting($content, $node->attrs);
        }

        return [new Div($this->edit->blocks($content), attrs: $node->attrs, pos: $node->pos, dir: $node->dir, lang: $node->lang)];
    }

    /**
     * C2-H-034, C2-H-035: the paragraph that an extension leaves at the start of an item keeps its `<p>` only in a loose
     * list. Beside an authored paragraph, which stays bare, the list stays tight.
     */
    private function list(ListNode $node): ListNode
    {
        $lowers = false;
        foreach ($node->children as $item) {
            $lead = $item instanceof ListItem ? $this->lead($item->children) : null;
            if ($lead instanceof Paragraph || $lead instanceof IncludeNode) {
                return $node;
            }
            $lowers = $lowers || ($lead instanceof BlockExtension && $this->leavesParagraph($lead));
        }

        return $lowers ? $node->withSpacing(ListSpacing::Loose) : $node;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function lead(array $nodes): BlockContent|Node|null
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Comment) {
                return $node;
            }
        }

        return null;
    }

    private function leavesParagraph(BlockExtension $node): bool
    {
        do {
            if ($node->lang !== null || $node->dir !== null || $this->isWritten($node->attrs)) {
                return false;
            }
            $node = $this->lead($node->fallback);
        } while ($node instanceof BlockExtension);

        return $node instanceof Paragraph;
    }

    /**
     * C2-H-116: the renderer reports a reserved key that it drops, so the first block without attributes takes such keys.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $content
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function reporting(array $content, ?Attributes $attrs): array
    {
        $reserved = $this->reserved($attrs);
        $out = [];
        foreach ($content as $block) {
            if ($reserved !== [] && $block instanceof Attributed && $block->attributes() === null) {
                $block = $block->withAttrs(new Attributes(keyValues: $reserved));
                $reserved = [];
            }
            $out[] = $block;
        }

        return $out;
    }

    /**
     * The pairs whose keys the renderer drops and reports (C2-H-116).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function reserved(?Attributes $attrs): array
    {
        $policy = new AttrValuePolicy();
        $reserved = [];
        foreach ($attrs->keyValues ?? [] as $pair) {
            $name = strtolower($pair[0]);
            if ($policy->omitsName($name) && !$policy->blockedName($name)) {
                $reserved[] = $pair;
            }
        }

        return $reserved;
    }

    /**
     * Whether the renderer writes one of the attributes. A div without any is not what the extension node renders to.
     */
    private function isWritten(?Attributes $attrs): bool
    {
        if ($attrs === null) {
            return false;
        }
        if ($attrs->id !== null || ($attrs->classes ?? []) !== []) {
            return true;
        }
        $policy = new AttrValuePolicy();
        foreach ($attrs->keyValues ?? [] as [$key]) {
            $name = strtolower($key);
            if (!$policy->omitsName($name) && !($name === 'style' && $this->stripsStyle)) {
                return true;
            }
        }

        return false;
    }
}

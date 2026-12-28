<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use WeakMap;

/**
 * C2-X-023, C2-W-117: without its matcher, the inline source of an extension reads back as the core inline extension of
 * the source name. The writer writes that node, so the read-back comparison finds it lost where the source is text. The
 * node keeps the source record, whose body the writer spells as it stands (C2-X-027) and no comparison reads, and its
 * fallback where the source may be text.
 *
 * @internal
 */
final class CoreSources
{
    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node\InlineExtension|null> The core reading of each source text.
     */
    private array $readings = [];

    /**
     * @var array<string, bool> Whether each extension name of the tree stands in it only as core nodes.
     */
    private array $replaced = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem> The declarations of the readings by name.
     */
    private array $declared = [];

    private bool $mayMisplace = false;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Value\InlineExtensionSource, \MarkupCarve\Carve\Ast\Node\InlineExtension> The supplied
     *   node of each core node, by the source record of the core node.
     */
    private readonly WeakMap $supplied;

    /**
     * Whether the next list is that of small caps, which are written as their content behind what stands before them.
     */
    private bool $isCapsContent = false;

    private readonly RegisteredMatchers $registered;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Writer\State $state Holds the definitions of the document and its repair budget.
     * @param array<object|string> $extensions The registered extensions.
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly State $state,
        private readonly array $extensions,
    ) {
        $this->registered = new RegisteredMatchers($extensions);
        $this->supplied = new WeakMap();
    }

    /**
     * `$tree` with each such extension as its core node, at the same path.
     */
    public function in(Document $tree): Document
    {
        $rewriter = new ChildListRewriter($this->cores(...), enter: $this->enters(...));
        $core = $rewriter->document($tree);
        if ($core === $tree) {
            return $tree;
        }
        // A read-back without the extension has no declaration of it.
        $declared = $this->declared;
        foreach ($tree->extensions ?? [] as $extension) {
            if (!($this->replaced[$extension->name] ?? false)) {
                $declared[$extension->name] = $extension;
            }
        }

        return $core->withExtensions($declared === [] ? null : array_values($declared));
    }

    /**
     * The supplied extension that a core node stands for.
     */
    public function suppliedOf(InlineExtension $core): ?InlineExtension
    {
        return $core->source === null ? null : $this->supplied[$core->source] ?? null;
    }

    public function hasCores(): bool
    {
        return count($this->supplied) > 0;
    }

    /**
     * `$tree` with its core extensions as a parse gives them, for a check against the schema.
     */
    public function withoutRecords(Document $tree): Document
    {
        return (new ChildListRewriter($this->parsed(...)))->document($tree);
    }

    public function isRegistered(Node $node): bool
    {
        return ($node instanceof InlineExtension || $node instanceof BlockExtension) && $this->registered->has($node->name);
    }

    private function enters(Node $node): bool
    {
        $this->isCapsContent = $node instanceof SmallCaps;

        // A registered transform reads the slots of its node, so they stay as they are.
        return !$this->isRegistered($node);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function cores(array $nodes): array
    {
        $firstMayBar = $this->isCapsContent;
        $this->isCapsContent = false;
        $cores = array_map($this->core(...), $nodes);
        foreach ($cores as $at => $node) {
            if (!$node instanceof InlineExtension || $node->source === null) {
                continue;
            }
            if (!$this->isUnread($node) && !($at === 0 ? $firstMayBar : $this->mayBar($cores[$at - 1]))) {
                continue;
            }
            $this->mayMisplace = true;
            $supplied = $nodes[$at];
            if ($supplied !== $node && $supplied instanceof InlineExtension) {
                $cores[$at] = $node->withFallback($supplied->fallback);
            }
        }

        return $cores;
    }

    /**
     * Whether some source of the tree may not read back where it stands, so that a write has to show it.
     */
    public function mayMisplace(): bool
    {
        return $this->mayMisplace;
    }

    private function isUnread(Node $node): bool
    {
        return !$this->read->isCoreSource($node) && !$this->isRegistered($node);
    }

    /**
     * Whether an extension source may not start behind `$node`: false only for the kinds that never end in a letter or
     * a colon.
     */
    private function mayBar(Node $node): bool
    {
        return match (true) {
            $node instanceof Text => $node->value === '' || Chars::isWord(Chars::before($node->value, strlen($node->value))),
            $node instanceof InlineExtension => !$this->read->isCoreSource($node) || $node->fallback !== null,
            // An empty pair is written as nothing.
            $node instanceof Strong, $node instanceof Emphasis => !($node->children[0] ?? null) instanceof Text
                || $node->children[0]->value === '',
            // A collapsed or shortcut link without content is written as nothing too; a full one keeps its label.
            $node instanceof Link => $node->children === []
                && in_array($node->refForm, [RefForm::Collapsed, RefForm::Shortcut], true),
            $node instanceof SoftBreak, $node instanceof Code => false,
            default => true,
        };
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function parsed(array $nodes): array
    {
        foreach ($nodes as $at => $node) {
            if ($this->read->isCoreSource($node)) {
                $nodes[$at] = $this->read->without($node, 'source', 'fallback', 'version');
            }
        }

        return $nodes;
    }

    /**
     * The `version` of the core node lists the kinds of the supplied node and below it, which its body need not hold
     * (`NodeRead::suppliedKinds()`).
     */
    private function core(Node $node): Node
    {
        // The rewriter enters the content of a core node too, which is read already.
        if ((!$node instanceof InlineExtension && !$node instanceof BlockExtension) || $this->read->isCoreSource($node)) {
            return $node;
        }
        $text = $node instanceof InlineExtension && !$this->isRegistered($node) ? $this->read->inlineSourceText($node) : null;
        $reading = $node instanceof InlineExtension && $text !== null ? $this->reading($node, $text) : null;
        $this->replaced[$node->name] = $reading !== null && ($this->replaced[$node->name] ?? true);
        if ($reading === null) {
            return $node;
        }

        // Two supplied nodes can share a source record.
        $source = $node->source === null ? null : clone $node->source;
        if ($source !== null) {
            $this->supplied[$source] = $node;
        }

        return new InlineExtension(
            children: $reading->children,
            name: $reading->name,
            attrs: $node->attrs,
            pos: $node->pos,
            segments: $node->segments,
            dir: $node->dir,
            lang: $node->lang,
            version: implode(' ', array_keys($this->kinds($node))),
            source: $source,
            id: $node->id,
            data: $node->data,
            metadata: $node->metadata,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, true> $kinds
     *
     * @return array<string, true> `$kinds` with those of `$node` and of each node below it.
     */
    private function kinds(Node $node, array $kinds = []): array
    {
        $kinds[$node->type()->value] = true;
        foreach ($this->read->childList($node) as $child) {
            $kinds = $this->kinds($child, $kinds);
        }

        return $kinds;
    }

    /**
     * The core node the source text reads as, null where it reads as another node.
     */
    private function reading(InlineExtension $node, string $text): ?InlineExtension
    {
        if (array_key_exists($text, $this->readings)) {
            return $this->readings[$text];
        }
        $read = ExtensionSource::coreReading($node, $text, $this->extensions, $this->state);
        $core = null;
        foreach ($read->children ?? [] as $block) {
            $core ??= $block instanceof Paragraph ? $block->children[0] ?? null : null;
        }
        // Another registered matcher may claim the source.
        if (!$core instanceof InlineExtension || str_contains($core->name, Position::QUALIFIED_NAME_SEPARATOR)) {
            return $this->readings[$text] = null;
        }
        foreach ($read->extensions ?? [] as $extension) {
            $this->declared[$extension->name] = $extension;
        }

        return $this->readings[$text] = $core;
    }
}

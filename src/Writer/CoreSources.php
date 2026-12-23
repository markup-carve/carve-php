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
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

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
    }

    /**
     * `$tree` with each such extension as its core node, at the same path.
     */
    public function in(Document $tree): Document
    {
        // A registered transform reads the slots of its node, so they stay as they are.
        $rewriter = new ChildListRewriter($this->cores(...), enter: fn (Node $node): bool => !$this->isRegistered($node));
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

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function cores(array $nodes): array
    {
        $cores = array_map($this->core(...), $nodes);
        foreach ($cores as $at => $node) {
            if (!$node instanceof InlineExtension || $node->source === null) {
                continue;
            }
            if (!$this->isUnread($node) && ($at === 0 || !$this->mayBar($cores[$at - 1]))) {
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
     * The core node keeps the `version` where the supplied node has no children, which tells the content of its body from
     * content of the tree (`NodeRead::hasOnlyBody()`).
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

        return new InlineExtension(
            children: $this->readContent($node, $reading),
            name: $reading->name,
            attrs: $node->attrs,
            pos: $node->pos,
            segments: $node->segments,
            dir: $node->dir,
            lang: $node->lang,
            version: $node->children === [] ? $node->version : null,
            source: $node->source,
            id: $node->id,
        );
    }

    /**
     * The content of `$reading`, where each extension that has no children in `$supplied` keeps its `version` as well.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function readContent(InlineExtension $supplied, InlineExtension $reading): array
    {
        $extensions = [];
        $collect = function (Node $node) use (&$extensions, &$collect): ?Node {
            if ($node instanceof InlineExtension) {
                $extensions[] = $node;

                return null;
            }

            return $this->read->withEachNode($node, $collect);
        };
        $this->read->withEachNode($supplied, $collect, ['fallback', 'slots']);
        if ($extensions === []) {
            return $reading->children;
        }
        $next = 0;
        $mark = function (Node $node) use ($extensions, &$next, &$mark): ?Node {
            if (!$node instanceof InlineExtension) {
                return $this->read->withEachNode($node, $mark);
            }
            $twin = $extensions[$next++] ?? null;
            if ($twin?->source === null || $twin->source->name !== $node->name) {
                return null;
            }

            return $this->read->with($node, $twin->children === [] ? ['version' => $twin->version, 'source' => $twin->source]
                : ['children' => $this->readContent($twin, $node)]);
        };
        $marked = $this->read->withEachNode($reading, $mark, ['fallback', 'slots']);

        return $marked instanceof InlineExtension ? $marked->children : $reading->children;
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

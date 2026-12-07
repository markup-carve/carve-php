<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Include\TypedExpander;
use MarkupCarve\Carve\Include\TypedIncludedSource;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Layout\LayoutFacts;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\TypedDefinitions;
use MarkupCarve\Carve\Resolve\TypedResolver;
use MarkupCarve\Carve\Utf8;
use SplObjectStorage;

/**
 * Direct readonly construction from block callbacks. Unsupported frame kinds are deliberately
 * refused until their typed closure path is implemented; callers must never receive a partial tree.
 *
 * @internal
 */
final class TypedTreeSink implements Sink
{
    public ?Document $root = null;

    public bool $hasDefinition = false;

    public bool $hasInclude = false;

    public bool $hasSnippetUse = false;

    public bool $hasSnippetDefinition = false;

    public TypedFindings $findings;

    private TypedLeafFactory $leaves;

    /**
     * @var list<\MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    private array $stack = [];

    private InlineContext $context;

    private TypedDefinitions $definitions;

    /**
     * @var list<\MarkupCarve\Carve\Block\Frame>
     */
    private array $includes = [];

    /**
     * The open root of an included file, which resolves with the document that includes it.
     */
    public ?TypedFrameBuilder $open = null;

    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Block\Frame>
     */
    private SplObjectStorage $definitionFrames;

    /**
     * Folded keys of the top-level link definitions (C2-N-019).
     *
     * @var array<string, true>
     */
    public array $ownLinkKeys = [];

    /**
     * Folded terms of the top-level abbreviation definitions, the first of each (C2-N-019).
     *
     * @var array<string, string>
     */
    public array $ownAbbreviations = [];

    /**
     * @param string $source
     * @param bool $positions
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds $headingIds
     * @param bool $includeResolverConfigured
     * @param \MarkupCarve\Carve\Layout\LayoutFacts|null $layout
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines
     * @param \MarkupCarve\Carve\Include\TypedExpander|null $expander Expands the includes before resolution.
     * @param \MarkupCarve\Carve\Include\TypedIncludedSource|null $included Set for the parse of an included file.
     */
    public function __construct(
        private string $source,
        bool $positions = true,
        private HeadingIds $headingIds = HeadingIds::KeepCase,
        private bool $includeResolverConfigured = false,
        ?LayoutFacts $layout = null,
        ?OwnLines $ownLines = null,
        private ?TypedExpander $expander = null,
        private ?TypedIncludedSource $included = null,
    ) {
        $this->findings = new TypedFindings($source, $included?->origin);
        $this->definitionFrames = new SplObjectStorage();
        $this->context = new InlineContext();
        $this->definitions = $included->scope ?? new TypedDefinitions();
        $this->leaves = new TypedLeafFactory($source, $positions, $this->findings, $layout, $ownLines, $included?->positions);
    }

    /**
     * The frame of a top-level link or abbreviation definition.
     */
    public function frameOf(Node $definition): ?Frame
    {
        return $this->definitionFrames[$definition] ?? null;
    }

    public function leaves(): TypedLeafFactory
    {
        return $this->leaves;
    }

    public function definitions(): TypedDefinitions
    {
        return $this->definitions;
    }

    /**
     * @return list<\MarkupCarve\Carve\Block\Frame>
     */
    public function includeFrames(): array
    {
        return $this->includes;
    }

    public function enter(Frame $frame, Frame $parent): void
    {
        if (
            !in_array($frame->kind, [
                Frame::DOCUMENT, Frame::QUOTE, Frame::FOOTNOTE, Frame::LIST,
                Frame::ITEM, Frame::DLIST, Frame::DESC, Frame::DIV,
            ], true)
        ) {
            throw new LogicException('Typed container closure is not implemented');
        }
        $inherited = $parent->handle instanceof TypedFrameBuilder && $parent->handle->hardBreaks;
        $hardBreaks = $frame->kind === Frame::DIV && (
            $frame->sigilClass === 'hardbreaks' || $frame->nameClass === 'hardbreaks'
            || ($frame->attrs !== null && in_array('hardbreaks', $frame->attrs->classes, true))
        );
        $frame->handle = new TypedFrameBuilder($frame, $inherited || $hardBreaks);
        $this->stack[] = $frame->handle;
        if ($frame->kind === Frame::FOOTNOTE) {
            $this->hasDefinition = true;
        }
    }

    public function leaf(Frame $frame, Frame $parent): void
    {
        $builder = $parent->handle;
        if (!$builder instanceof TypedFrameBuilder) {
            throw new LogicException('Typed parent frame is missing');
        }
        $this->findings->authored($frame);
        if (isset(TypedFrameBuilder::INLINE_KINDS[$frame->kind])) {
            $frame->handle = new TypedFrameBuilder($frame, $builder->hardBreaks);
            $builder->place($frame->handle, $frame->start, $frame->own >= 0 ? $frame->own : $frame->start);
            if ($frame->kind === Frame::SNIPPET_DEF) {
                $this->hasSnippetDefinition = true;
                $this->findings->snippetDefinition($frame);
            }

            return;
        }
        // Cells and lines read the document's definitions, so they close with the rest of the inline content.
        $deferred = $frame->kind === Frame::TABLE || $frame->kind === Frame::LINE_BLOCK;
        $node = $deferred ? new TypedFrameBuilder($frame, $builder->hardBreaks, leaf: true) : $this->leaves->create($frame);
        $frame->handle = $node;
        $builder->place($node, $frame->start, $frame->own >= 0 ? $frame->own : $frame->start);
        $this->recordLeafFindings($frame);
        $this->findings->definition($frame, $parent->kind === Frame::DOCUMENT);
        if (($frame->kind === Frame::LINK_DEF || $frame->kind === Frame::ABBR_DEF) && $node instanceof Node) {
            $this->define($node, $frame, $parent->kind === Frame::DOCUMENT);
            $this->hasDefinition = true;
        } elseif ($frame->kind === Frame::INCLUDE) {
            $this->hasInclude = true;
            $this->includes[] = $frame;
        } elseif ($frame->kind === Frame::SNIPPET_USE) {
            $this->hasSnippetUse = true;
        }
    }

    private function recordLeafFindings(Frame $frame): void
    {
        $this->findings->noteFrame($frame);
        if (!$frame->closed) {
            $unclosed = match ($frame->kind) {
                Frame::CODE => DiagnosticCode::UnclosedCodeFence,
                Frame::COMMENT_BLOCK => DiagnosticCode::UnclosedCommentFence,
                Frame::LINE_BLOCK => DiagnosticCode::UnclosedContainerFence,
                Frame::FRONTMATTER => DiagnosticCode::UnclosedFrontmatter,
                default => null,
            };
            if ($unclosed !== null) {
                $this->findings->note($frame, $unclosed);
            }
        }
        if ($frame->kind === Frame::LINE_BLOCK) {
            foreach ([...$frame->hiddenComments, $frame->lineComment] as $comment) {
                if ($comment !== null && !$comment->closed) {
                    $this->findings->note($comment, DiagnosticCode::UnclosedCommentFence);
                }
            }
        }
    }

    public function exit(Frame $frame): void
    {
        $builder = array_pop($this->stack);
        if (!$builder instanceof TypedFrameBuilder || $builder->frame !== $frame) {
            throw new LogicException('Typed container closure is not implemented');
        }
        if ($frame->kind === Frame::DOCUMENT) {
            $included = $this->included;
            if ($included !== null) {
                $this->inherit($included);
                if (!$included->standalone) {
                    $this->open = $builder;

                    return;
                }
            }
            $this->leaves->useContext($this->context);
            if ($this->hasInclude) {
                $this->expander?->expand($builder, $this);
            }
            (new TypedResolver($this->leaves, $this->definitions, $this->headingIds, strlen($this->source)))
                ->resolve($builder);
            $children = $this->closedChildren($builder, $this->leaves);
            $root = new Document(
                $this->leaves->blockChildren($children),
                '2.0',
                strlen($this->source),
                stages: $this->includeResolverConfigured
                    ? ['includeExpansion', ...Resolver::STAGES] : Resolver::STAGES,
            );
            $this->root = $root;
            // The document frame and its builder point at each other; left in place, the cycle holds every closed
            // child until the collector runs.
            $builder->frame->handle = null;
            $this->recordIncludeFindings();
            $this->findings->finishDefinitions($root);
            $this->findings->duplicateAuthoredIds($root);

            return;
        }
        $parent = $this->stack[count($this->stack) - 1] ?? null;
        if ($parent === null) {
            throw new LogicException('Typed parent frame is missing');
        }
        if ($frame->kind === Frame::FOOTNOTE) {
            $this->context->footnoteKeys[Chars::fold($frame->value)] = true;
            if ($parent->frame->kind === Frame::DOCUMENT) {
                $this->definitions->addFootnote(Utf8::repairIfNeeded($frame->value), $builder);
            }
        }
        // Titles are inline content too: every container closes once the definitions are known.
        $parent->append($builder, $frame->start);
        $this->findings->authored($frame);
        $this->findings->definition($frame, $parent->frame->kind === Frame::DOCUMENT);
        if ($frame->kind === Frame::DIV) {
            $this->findings->noteFrame($frame);
            if (!$frame->closed) {
                $this->findings->note($frame, DiagnosticCode::UnclosedContainerFence);
            }
        }
    }

    /**
     * An included file's inline pass also sees the definitions of the files that include it (C2-N-019).
     */
    private function inherit(TypedIncludedSource $included): void
    {
        $this->context->linkKeys += $included->linkKeys;
        foreach ($included->abbreviations as $key => $expansion) {
            $this->context->abbreviations[$key] ??= $expansion;
        }
        $this->leaves->useContext($this->context);
    }

    /**
     * The inline pass sees every definition (C2-I-125); references resolve against top-level ones only. The keys are
     * read as the engine sink spells them, before C2-B-218 repairs the rest of the bytes.
     */
    private function define(Node $definition, Frame $frame, bool $topLevel): void
    {
        if ($definition instanceof LinkReferenceDefinition) {
            $key = Chars::fold(NodeFactory::v($frame->value));
            $this->context->linkKeys[$key] = true;
            if ($topLevel) {
                $this->definitions->addLink($definition);
                $this->ownLinkKeys[$key] = true;
                $this->definitionFrames[$definition] = $frame;
            }
        } elseif ($definition instanceof AbbreviationDef) {
            // C2-B-084: the first definition of a term counts.
            $key = Chars::fold($frame->value);
            $this->context->abbreviations[$key] ??= NodeFactory::v($frame->href);
            if ($topLevel) {
                $this->definitions->addAbbreviation($definition);
                $this->ownAbbreviations[$key] ??= NodeFactory::v($frame->href);
                $this->definitionFrames[$definition] = $frame;
            }
        }
    }

    private function recordIncludeFindings(): void
    {
        if ($this->includeResolverConfigured) {
            return;
        }
        foreach ($this->includes as $frame) {
            $node = $frame->handle;
            if ($node instanceof IncludeNode) {
                $this->findings->includeWithoutResolver($frame, $node);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $builder
     * @param \MarkupCarve\Carve\Block\TypedLeafFactory $leaves The factory of the file the builder was parsed from.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function closedChildren(TypedFrameBuilder $builder, TypedLeafFactory $leaves): array
    {
        return $this->closedList($builder->children, $leaves);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Block\TypedFrameBuilder> $items
     * @param \MarkupCarve\Carve\Block\TypedLeafFactory $leaves
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function closedList(array $items, TypedLeafFactory $leaves): array
    {
        $children = [];
        foreach ($items as $child) {
            $children[] = $child instanceof TypedFrameBuilder ? $this->closePending($child, $child->leaves ?? $leaves) : $child;
        }

        return $children;
    }

    private function closePending(TypedFrameBuilder $builder, TypedLeafFactory $leaves): Node
    {
        $frame = $builder->frame;
        if ($builder->inline) {
            if ($builder->paired === null) {
                $children = $leaves->plainInline($frame, $builder->hardBreaks);
            } else {
                $children = $leaves->drainInline($builder->paired);
                $builder->paired = null;
            }
            $node = $leaves->inlineParent($frame, $children, $builder->generatedId);
        } elseif ($builder->leaf) {
            $node = $leaves->withFollowers(
                $builder->closed ?? $leaves->create($frame),
                $this->closedChildren($builder, $leaves),
            );
            if ($builder->expansion !== null && $node instanceof IncludeNode) {
                $node = $node->withChildren($leaves->blockChildren($this->closedList($builder->expansion->children, $leaves)));
            }
        } else {
            $node = $leaves->container($frame, $this->closedChildren($builder, $leaves));
        }

        $frame->handle = $builder->caption === null
            ? $node : $leaves->withCaption($node, $builder->caption, $frame, $builder->hardBreaks);

        return $frame->handle;
    }

    public function caption(Frame $caption, Frame $parent, Frame $target): void
    {
        $builder = $parent->handle;
        if (!$builder instanceof TypedFrameBuilder) {
            throw new LogicException('Typed caption parent is missing');
        }
        foreach ($builder->children as $at => $child) {
            if ($child !== $target->handle) {
                continue;
            }
            if (!$child instanceof TypedFrameBuilder) {
                $child = new TypedFrameBuilder($target, $builder->hardBreaks, leaf: true, closed: $child);
                $builder->children[$at] = $child;
                $target->handle = $child;
            }
            $figure = NodeType::tryFrom($target->node) === NodeType::FigureGroup;
            if ($figure || ($target->kind === Frame::TABLE && $target->delimited === '')) {
                array_push($child->children, ...$this->captionComments($builder, $at));
            }
            $child->caption = $caption;

            return;
        }

        throw new LogicException('Typed caption target is missing');
    }

    /**
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\Generated\Comment>
     */
    private function captionComments(TypedFrameBuilder $parent, int $at): array
    {
        $followers = [];
        foreach (array_slice($parent->children, $at + 1) as $follower) {
            if (!$follower instanceof Comment) {
                throw new LogicException('Caption followers must be comments');
            }
            $followers[] = $follower;
        }
        $parent->cut($at + 1);

        return $followers;
    }
}

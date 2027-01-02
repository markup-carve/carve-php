<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Include\TypedExpander;
use MarkupCarve\Carve\Include\TypedIncludedSource;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Layout\LayoutFacts;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\TypedDefinitions;
use MarkupCarve\Carve\Resolve\TypedResolver;
use MarkupCarve\Carve\Utf8;
use MarkupCarve\Carve\Writer\ReadbackScope;
use SplObjectStorage;
use function count;
use function in_array;
use function strlen;

/**
 * Direct readonly construction from block callbacks. Unsupported frame kinds are deliberately
 * refused until their typed closure path is implemented; callers must never receive a partial tree.
 *
 * @internal
 */
final class TypedTreeSink implements Sink
{
    /**
     * Bytes that can introduce a result resolved after block parsing; headings are tracked from parsed frames.
     *
     * @var string
     */
    private const DEFERRED_SYNTAX = '\\`!$<%:@[]^*/';

    /**
     * @var array<int, true>
     */
    private const CONTAINERS = [
        Frame::DOCUMENT => true,
        Frame::QUOTE => true,
        Frame::FOOTNOTE => true,
        Frame::LIST => true,
        Frame::ITEM => true,
        Frame::DLIST => true,
        Frame::DESC => true,
        Frame::DIV => true,
    ];

    public ?Document $root = null;

    public bool $hasDefinition = false;

    public bool $hasInclude = false;

    public bool $hasSnippetUse = false;

    public bool $hasSnippetDefinition = false;

    /**
     * See ParseOrigin.
     *
     * @var array<string, string>
     */
    public array $keyTexts = [];

    private bool $hasHeading = false;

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

    public readonly ?TypedPositions $positions;

    /**
     * @param string $source
     * @param bool $positions
     * @param \MarkupCarve\Carve\Option\HeadingIds $headingIds
     * @param bool $includeResolverConfigured
     * @param \MarkupCarve\Carve\Layout\LayoutFacts|null $layout
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines
     * @param \MarkupCarve\Carve\Include\TypedExpander|null $expander Expands the includes before resolution.
     * @param \MarkupCarve\Carve\Include\TypedIncludedSource|null $included Set for the parse of an included file.
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope The link keys and abbreviations of an outer document,
     *   in place of the source's own (a writer read-back of one group).
     * @param array<string, string> $symbols The `symbols` that number caption labels (C2-H-150, C2-B-208).
     * @param \MarkupCarve\Carve\Block\ClaimScope|null $claimScope Without `$positions`: positions for the nodes a claim
     *   transform may be handed.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes The quote glyphs heading ids resolve with.
     * @param bool $textPositions Whether inline texts and soft breaks take positions (`TypedPositions::$texts`).
     * @param bool $findingsRead Whether the caller reads the parse findings; without them the duplicate id walk is skipped.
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
        private ?ReadbackScope $scope = null,
        private array $symbols = [],
        private ?ClaimScope $claimScope = null,
        private ?array $quotes = null,
        bool $textPositions = true,
        private bool $findingsRead = true,
    ) {
        $this->findings = new TypedFindings($source, $included?->origin);
        $this->definitionFrames = new SplObjectStorage();
        $this->context = new InlineContext();
        $this->definitions = $included->scope ?? new TypedDefinitions();
        if ($positions) {
            $this->claimScope = null;
        }
        $this->positions = match (true) {
            $included?->positions !== null => $included->positions,
            $this->claimScope !== null => new TypedPositions($source, scope: $this->claimScope),
            $positions => new TypedPositions($source, texts: $textPositions),
            default => null,
        };
        $this->leaves = new TypedLeafFactory(
            $source,
            $positions || $this->claimScope !== null,
            $this->findings,
            $layout,
            $ownLines,
            $this->positions,
        );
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
        if (!isset(self::CONTAINERS[$frame->kind])) {
            throw new LogicException('Typed container closure is not implemented');
        }
        $inherited = $parent->handle instanceof TypedFrameBuilder && $parent->handle->hardBreaks;
        $hardBreaks = $frame->kind === Frame::DIV && (
            $frame->sigilClass === 'hardbreaks' || $frame->nameClass === 'hardbreaks'
            || ($frame->attrs !== null && in_array('hardbreaks', $frame->attrs->classes, true))
        );
        $frame->handle = new TypedFrameBuilder($frame, $inherited || $hardBreaks);
        if ($this->claimScope !== null && $frame->kind === Frame::DIV) {
            $frame->handle->claimable = $this->leaves->enterClaim($frame);
        }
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
        if ($frame->attrs?->id !== null) {
            $this->findings->authored($frame);
        }
        if (isset(TypedFrameBuilder::INLINE_KINDS[$frame->kind])) {
            $this->inlineLeaf($frame, $builder);

            return;
        }
        // Cells and lines read the document's definitions, so they close with the rest of the inline content.
        $deferred = $frame->kind === Frame::TABLE || $frame->kind === Frame::LINE_BLOCK;
        $node = $deferred ? new TypedFrameBuilder($frame, $builder->hardBreaks, leaf: true)
            : ($this->claimScope === null ? $this->leaves->create($frame) : $this->claimed($frame));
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

    private function inlineLeaf(Frame $frame, TypedFrameBuilder $builder): void
    {
        if ($frame->kind === Frame::HEADING) {
            $this->hasHeading = true;
        }
        $inline = new TypedFrameBuilder($frame, $builder->hardBreaks);
        $frame->handle = $inline;
        $builder->place($inline, $frame->start, $frame->own >= 0 ? $frame->own : $frame->start);
        if ($frame->kind === Frame::SNIPPET_DEF) {
            $this->hasSnippetDefinition = true;
            $this->findings->snippetDefinition($frame);
        }
        if ($this->claimScope === null) {
            $inline->close($this->leaves);

            return;
        }
        $inline->claimable = $this->leaves->enterClaim($frame);
        $inline->close($this->leaves);
        if ($inline->claimable) {
            $this->leaves->leaveClaim();
        }
    }

    /**
     * A leaf closed at once, with positions when a claim transform may be handed it (`ClaimScope`).
     */
    private function claimed(Frame $frame): Node
    {
        if (!$this->leaves->enterClaim($frame)) {
            return $this->leaves->create($frame);
        }
        try {
            return $this->leaves->create($frame);
        } finally {
            $this->leaves->leaveClaim();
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
                    $this->findings->note($comment, DiagnosticCode::UnclosedCommentFence, host: $frame);
                }
            }
        }
    }

    public function exit(Frame $frame): void
    {
        $builder = array_pop($this->stack);
        if (!$builder instanceof TypedFrameBuilder || $frame->handle !== $builder) {
            throw new LogicException('Typed container closure is not implemented');
        }
        if ($frame->kind === Frame::DOCUMENT) {
            $this->closeDocument($frame, $builder);

            return;
        }
        $parent = $this->stack[count($this->stack) - 1] ?? null;
        if ($parent === null) {
            throw new LogicException('Typed parent frame is missing');
        }
        if ($frame->kind === Frame::FOOTNOTE) {
            $this->footnote($frame, $builder, $parent->kind === Frame::DOCUMENT);
        }
        // Titles are inline content too: every container closes once the definitions are known.
        $parent->append($builder, $frame->start);
        if ($frame->attrs?->id !== null) {
            $this->findings->authored($frame);
        }
        if ($frame->kind === Frame::DIV) {
            $this->findings->noteFrame($frame);
            if (!$frame->closed) {
                $this->findings->note($frame, DiagnosticCode::UnclosedContainerFence);
            }
        }
        $builder->close($this->leaves);
        if ($builder->claimable) {
            $this->leaves->leaveClaim();
        }
    }

    /**
     * A footnote's key and, at the top level, its definition. Of the containers, only a footnote is a definition.
     */
    private function footnote(Frame $frame, TypedFrameBuilder $builder, bool $topLevel): void
    {
        $this->context->footnoteKeys[Chars::fold($frame->value)] = true;
        if ($topLevel) {
            $this->definitions->addFootnote(Utf8::repairIfNeeded($frame->value), $builder);
        }
        $this->findings->definition($frame, $topLevel);
    }

    private function closeDocument(Frame $frame, TypedFrameBuilder $builder): void
    {
        $included = $this->included;
        if ($included !== null) {
            $this->inherit($included);
            if (!$included->standalone) {
                $this->open = $builder;

                return;
            }
        }
        $this->applyScope();
        $this->leaves->useContext($this->context);
        if ($this->hasInclude) {
            $this->expander?->expand($builder, $this);
        }
        // Without syntax that can produce a deferred result, closing the tree also closes its inline content.
        // Keep the resolver for external scopes and transforms, which can add definitions absent from this source.
        $direct = !$this->hasHeading && !$this->hasDefinition && !$this->hasInclude && !$this->hasSnippetUse
            && $this->included === null && $this->scope === null && $this->claimScope === null
            && $this->expander === null
            && strcspn($this->source, self::DEFERRED_SYNTAX) === strlen($this->source);
        if (!$direct) {
            $resolver = new TypedResolver(
                $this->leaves,
                $this->definitions,
                $this->headingIds,
                strlen($this->source),
                $this->symbols,
                $this->quotes,
            );
            $resolver->resolve($builder);
            if (str_contains($this->source, '{{')) {
                $this->keyTexts = $resolver->keyTexts();
            }
            // It holds the inline builders, which closing the tree frees one by one.
            unset($resolver);
        }
        $children = $builder->closeChildren($this->leaves);
        $root = new Document(
            $this->leaves->blockChildren($children),
            AstVersion::CURRENT,
            strlen($this->source),
            stages: $this->includeResolverConfigured
                ? [DocumentStage::IncludeExpansion, ...Resolver::DOCUMENT_STAGES] : Resolver::DOCUMENT_STAGES,
        );
        $this->root = $root;
        // The document frame and its builder point at each other; left in place, the cycle holds every closed
        // child until the collector runs.
        $frame->handle = null;
        $this->recordIncludeFindings();
        $this->findings->finishDefinitions($root);
        if ($this->findingsRead) {
            $this->findings->duplicateAuthoredIds($root);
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

    /**
     * A read in an outer document's scope takes its link keys and abbreviations in place of the source's own.
     */
    private function applyScope(): void
    {
        if ($this->scope === null) {
            return;
        }
        $this->context->inCell = $this->scope->inCell;
        if ($this->scope->folded) {
            $this->context->scopeFolded($this->scope->linkKeys, $this->scope->abbreviations);
        } else {
            $this->context->scope($this->scope->linkKeys, $this->scope->abbreviations);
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

    public function caption(Frame $caption, Frame $parent, Frame $target): void
    {
        $builder = $parent->handle;
        if (!$builder instanceof TypedFrameBuilder) {
            throw new LogicException('Typed caption parent is missing');
        }
        // From the end: only comments stand between a block and its caption.
        $at = count($builder->children) - 1;
        while ($at >= 0 && $builder->children[$at] !== $target->handle) {
            $at--;
        }
        if ($at < 0) {
            throw new LogicException('Typed caption target is missing');
        }
        $child = $builder->children[$at];
        if (!$child instanceof TypedFrameBuilder) {
            $child = new TypedFrameBuilder($target, $builder->hardBreaks, leaf: true, closed: $child);
            $child->claimable = $this->claimScope?->claims($target) ?? false;
            $builder->children[$at] = $child;
            $target->handle = $child;
        }
        $child->retain($target);
        if ($target->takesCaptionComments()) {
            array_push($child->children, ...$this->captionComments($builder, $at));
        }
        $child->caption = $caption;
    }

    /**
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\Comment>
     */
    private function captionComments(TypedFrameBuilder $parent, int $at): array
    {
        $followers = [];
        foreach ($parent->cut($at + 1) as $follower) {
            if (!$follower instanceof Comment) {
                throw new LogicException('Caption followers must be comments');
            }
            $followers[] = $follower;
        }

        return $followers;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Diagnostics\LineCounter;
use MarkupCarve\Carve\Diagnostics\ParseMessages;
use MarkupCarve\Carve\Layout\SourceLines;
use MarkupCarve\Carve\Node;
use function array_slice;
use function count;

/**
 * The direct shape: the block pass builds the tree nodes as it goes.
 *
 * @internal
 */
final class TreeSink implements Sink
{
    public ?Node $root = null;

    public Findings $findings;

    private NodeFactory $nodes;

    public bool $hasInclude = false;

    /**
     * Whether a block node with a definition key (a link, footnote or abbreviation definition) was made.
     */
    public bool $hasDefinition = false;

    /**
     * Whether a block snippet use was made (C2-B-237).
     */
    public bool $hasSnippetUse = false;

    /**
     * Whether a snippet definition was made (C2-B-236).
     */
    public bool $hasSnippetDefinition = false;

    /**
     * C2-B-111, C2-B-163: the leaves that report a missing closer.
     *
     * @var array<int, string>
     */
    private const UNCLOSED = [
        Frame::CODE => 'unclosed-code-fence',
        Frame::COMMENT_BLOCK => 'unclosed-comment-fence',
        Frame::LINE_BLOCK => 'unclosed-container-fence',
        Frame::FRONTMATTER => 'unclosed-frontmatter',
    ];

    private readonly LineCounter $lines;

    /**
     * @param string $s
     * @param int $linesAbove The lines of the file above the source, for a selection of an included file.
     */
    public function __construct(private string $s, int $linesAbove = 0)
    {
        $this->lines = new LineCounter($s, $linesAbove);
        $this->findings = new Findings();
        $this->nodes = new NodeFactory($s);
    }

    /**
     * @inheritDoc
     */
    public function enter(Frame $frame, Frame $parent): void
    {
        $node = $this->nodes->create($frame);
        if ($node->kind === NodeType::IncludeNode) {
            $this->hasInclude = true;
        }
        if (isset($node->f['key'])) {
            $this->hasDefinition = true;
        }
        $frame->handle = $node;
        if ($frame === $parent) {
            $this->root = $node;

            return;
        }
        /** @var \MarkupCarve\Carve\Node $parentNode */
        $parentNode = $parent->handle;
        $parentNode->children[] = $node;
    }

    /**
     * @inheritDoc
     */
    public function leaf(Frame $frame, Frame $parent): void
    {
        /** @var \MarkupCarve\Carve\Node $parentNode */
        $parentNode = $parent->handle;
        $node = $this->nodes->create($frame);
        if ($node->kind === NodeType::IncludeNode) {
            $this->hasInclude = true;
        }
        if (isset($node->f['key'])) {
            $this->hasDefinition = true;
        }
        if ($frame->kind === Frame::SNIPPET_USE) {
            $this->hasSnippetUse = true;
        } elseif ($frame->kind === Frame::SNIPPET_DEF) {
            $this->hasSnippetDefinition = true;
        }
        $frame->handle = $node;
        $this->note($frame, $node);
        if (!$frame->closed && isset(self::UNCLOSED[$frame->kind])) {
            $code = self::UNCLOSED[$frame->kind];
            $message = ParseMessages::ofFrame($code, $this->s, $frame, NodeType::from($node->type), -1, $this->lines);
            $this->findings->add($code, $node, message: $message);
        }
        if ($frame->kind === Frame::LINE_BLOCK) {
            $this->unclosedLineBlockComments($frame, $node);
        }
        $at = count($parentNode->children ?? []);
        // C2-B-091: a block placed by its own start, not by the attribute lines it took across a comment line.
        $key = $frame->own >= 0 ? $frame->own : $node->start;
        if ($at === 0 || $parentNode->children[$at - 1]->start <= $key) {
            $parentNode->children[] = $node;

            return;
        }
        $children = $parentNode->children;
        while ($at > 0 && $children[$at - 1]->start > $key) {
            $at--;
        }
        array_splice($children, $at, 0, [$node]);
        $parentNode->children = $children;
    }

    /**
     * C2-B-111, C2-B-123: a comment block in a line block body that is still open when the line block ends.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return void
     */
    private function unclosedLineBlockComments(Frame $frame, Node $node): void
    {
        $open = [];
        foreach ([...$frame->hiddenComments, $frame->lineComment] as $comment) {
            if ($comment !== null && !$comment->closed) {
                $open[$comment->start] = true;
            }
        }
        if ($open === []) {
            return;
        }
        $code = 'unclosed-comment-fence';
        foreach ($node->children ?? [] as $child) {
            if ($child->kind === NodeType::Comment && isset($open[$child->start])) {
                $this->findings->add($code, $child, message: ParseMessages::of($code, $this->s, $child, -1));
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function exit(Frame $frame): void
    {
        /** @var \MarkupCarve\Carve\Node $node */
        $node = $frame->handle;
        NodeFactory::finish($node, $frame);
        if ($frame->kind === Frame::DIV) {
            $this->note($frame, $node);
            if (!$frame->closed) {
                // C2-B-111, C2-B-132
                $code = 'unclosed-container-fence';
                $this->findings->add($code, $node, message: ParseMessages::of($code, $this->s, $node, -1));
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function caption(Frame $caption, Frame $parent, Frame $target): void
    {
        $parentNode = $parent->handle;
        $node = $target->handle;
        assert($parentNode instanceof Node && $node instanceof Node && $parentNode->children !== null);
        $children = $parentNode->children;
        $at = count($children) - 1;
        while ($at >= 0 && $children[$at] !== $node) {
            $at--;
        }
        if ($at < 0) {
            return;
        }
        $after = array_slice($children, $at + 1);
        $cap = Node::span(NodeType::Caption, $caption->start, $caption->end);
        $para = Node::span(NodeType::Paragraph, $caption->spans[0], $caption->end);
        $para->lines = $caption->spans;
        $cap->children = [$para];
        if ($node->kind === NodeType::FigureGroup || ($node->kind === NodeType::Table && $target->delimited === '')) {
            // C2-A-082, C2-B-138: a pipe table or a figure group takes the comments above its caption; behind a
            // delimited table, whose fence has closed, and any other block they stay siblings.
            foreach ($after as $comment) {
                $node->children[] = $comment;
            }
            $parentNode->children = array_slice($children, 0, $at + 1);
        }
        $node->f['caption'] = $cap;
        $node->end = $caption->end;
        $node->ownStart = $target->own;
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return void
     */
    private function note(Frame $frame, Node $node): void
    {
        foreach ($frame->findings as [$code, $from]) {
            $end = $from >= 0 ? $from + 1 : -1;
            $start = $from;
            if ($code === 'fence-title-syntax') {
                $end = (new SourceLines($this->s))->lineEnd($from);
                // C2-B-122: the finding starts at the further words; only a tab glued to a code fence run is itself reported.
                if ($node->kind !== NodeType::CodeBlock || $this->s[$from] !== "\t" || ($this->s[$from - 1] ?? '') !== '`') {
                    $start += strspn($this->s, " \t", $from, $end - $from);
                }
            }
            if ($code === 'fence-opener-fallback' && $from >= 0 && $this->s[$from] === '{') {
                $close = strpos($this->s, '}', $from);
                if ($close !== false) {
                    $end = $close + 1;
                }
            }
            $this->findings->add(
                $code,
                $node,
                start: $start,
                end: $end,
                message: ParseMessages::of($code, $this->s, $node, $from),
            );
        }
    }
}

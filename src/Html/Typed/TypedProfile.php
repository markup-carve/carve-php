<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\RenderProfile;
use WeakMap;

/**
 * A render profile over readonly nodes (C2-H-129, C2-H-163 to C2-H-167), the policy of Profile. A degraded inline node
 * is written here; a document that degrades a block, nests past the profile's limit or holds notes takes the engine
 * path.
 *
 * @internal
 */
final class TypedProfile
{
    use TypedChildren;

    /**
     * @var array<string, true>|null
     */
    private ?array $allowedBlock = null;

    /**
     * @var array<string, true>|null
     */
    private ?array $allowedInline = null;

    /**
     * @var array<string, true>
     */
    private array $deniedBlock;

    /**
     * @var array<string, true>
     */
    private array $deniedInline;

    private ?int $maxNesting;

    private ?int $maxLength;

    /**
     * C2-H-167: the words every link of the profile carries in `rel`.
     *
     * @var array<string>
     */
    public readonly array $rel;

    /**
     * Whether `link` is admitted, so a mention, a tag or an autolink may link.
     */
    public readonly bool $links;

    /**
     * Whether `heading` is admitted; a reference to a heading writes as unresolved otherwise (C2-H-177).
     */
    public readonly bool $headings;

    /**
     * C2-H-160: the `comment` profile writes a link whose destination the URL policy denies as its text.
     */
    private readonly bool $deniedLinksAsText;

    /**
     * True where the profile admits notes, false where it admits no part of them, so no note is numbered and each mark
     * writes its text (C2-H-165); null for a profile that admits some parts, which the engine writes.
     */
    public readonly ?bool $notes;

    /**
     * The silent blocks reported so far.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\BlockContent, true>|null
     */
    private ?WeakMap $silenced = null;

    /**
     * The blocks the engine degrades, by object id, each with the variant of its loss message: 1 where only the nesting
     * degrades a block of an allowed type.
     *
     * @var array<int, int>
     */
    private array $degraded = [];

    /**
     * Whether each paragraph met by `admits()` writes its inline nodes, by object id.
     *
     * @var array<int, bool>
     */
    private array $writes = [];

    public function __construct(public readonly RenderProfile $name)
    {
        $spec = Tables::PROFILES[$name->value];
        if (isset($spec['allowed_block'])) {
            $this->allowedBlock = array_fill_keys($spec['allowed_block'], true);
        }
        if (isset($spec['allowed_inline'])) {
            $this->allowedInline = array_fill_keys($spec['allowed_inline'], true);
        }
        $this->deniedBlock = array_fill_keys($spec['denied_block'] ?? [], true);
        $this->deniedInline = array_fill_keys($spec['denied_inline'] ?? [], true);
        $this->maxNesting = isset($spec['max_nesting']) ? (int)$spec['max_nesting'] : null;
        $this->maxLength = isset($spec['max_length']) ? (int)$spec['max_length'] : null;
        $this->rel = $spec['link_rel'] ?? [];
        $this->links = $this->allowsInlineType(NodeType::Link->value);
        $this->headings = $this->allowsBlockType(NodeType::Heading->value);
        $this->deniedLinksAsText = $name === RenderProfile::Comment;
        $parts = [
            $this->allowsInlineType(NodeType::FootnoteRef->value),
            $this->allowsInlineType(NodeType::InlineFootnote->value),
            $this->allowsBlockType(NodeType::Footnote->value),
        ];
        $this->notes = match (count(array_filter($parts))) {
            3 => true,
            0 => false,
            default => null,
        };
    }

    /**
     * Whether the readonly renderer writes `$doc` under the profile as the engine does, and which blocks it degrades:
     * those among the blocks of the document and the containers places() names, and no numbered note. Under `$strict` any
     * degraded node is a loss the engine reports.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param bool $strict
     */
    public function admits(Document $doc, bool $strict): bool
    {
        $this->degraded = [];
        $this->writes = [];
        // Notes are numbered over the whole tree, degraded blocks included: a profile that admits some parts of them
        // is the engine's. Only a render with its source refuses a source past the profile's limit; a tree, or a parse
        // without positions, has none.
        $source = TypedSources::origin($doc)?->source;
        if ($this->notes === null || ($this->maxLength !== null && $source !== null && strlen($source) > $this->maxLength)) {
            return false;
        }
        $stack = [];
        foreach ($doc->children as $child) {
            $stack[] = [$child, 0, false, null];
        }
        while ($stack !== []) {
            [$node, $level, $inDegraded, $parent] = array_pop($stack);
            // C2-N-090: a definition writes nothing at its place; a use writes its copy, judged where it is written. A
            // degraded block writes the text of the copy (TypedSnippets::text()).
            if ($node instanceof SnippetUse && !$inDegraded && $this->verdict($node, $level, $strict) === null) {
                return false;
            }
            if ($node instanceof SnippetDefinition || $node instanceof SnippetUse) {
                $this->judgeDefinition($node, $level, $strict, $inDegraded);

                continue;
            }
            if (!$inDegraded) {
                if ($node instanceof ListNode || $node instanceof BlockQuote || $node instanceof Div || $node instanceof Admonition) {
                    $level++;
                }
                $verdict = $this->verdict($node, $level, $strict);
                // A comment among the inline nodes of a paragraph that writes them is the inline renderer's, which
                // reports it and drops it with its line break (C2-H-069).
                if ($verdict === false && $node instanceof Comment && !$this->places($parent) && $this->writesInlines($parent)) {
                    continue;
                }
                // A paragraph of only comments writes nothing; the renderer reports its comments where it stood.
                if ($verdict === false && $node instanceof Comment && $parent instanceof Paragraph) {
                    continue;
                }
                // Only the blocks of the document, a quote and a list item are degraded here; the other containers lay
                // a degraded block out beside its siblings on the engine path.
                if ($verdict === null || ($verdict === false && !$this->places($parent))) {
                    return false;
                }
                if ($verdict === false) {
                    $this->degraded[spl_object_id($node)] = $this->variant($node, $level);
                    $inDegraded = true;
                }
            }
            try {
                $kids = $this->childrenOf($node)[1];
            } catch (UnsupportedNode $refused) {
                $kids = $this->extensionNodes($node, $refused);
            }
            foreach ($kids as $kid) {
                $stack[] = [$kid, $level, $inDegraded, $node];
            }
        }

        return true;
    }

    /**
     * Whether a paragraph writes its inline nodes: one of comments and breaks only writes nothing (C2-H-018).
     */
    private function writesInlines(?object $parent): bool
    {
        if (!$parent instanceof Paragraph) {
            return true;
        }
        $id = spl_object_id($parent);
        if (isset($this->writes[$id])) {
            return $this->writes[$id];
        }
        foreach ($parent->children as $kid) {
            if (!$kid instanceof Comment && !$kid instanceof SoftBreak && !$kid instanceof HardBreak) {
                return $this->writes[$id] = true;
            }
        }

        return $this->writes[$id] = false;
    }

    /**
     * Whether a block degraded in `$parent` is written here: in the document (null), a quote, a list item, a
     * description, a div, an admonition, a directive or a note.
     */
    private function places(?object $parent): bool
    {
        return $parent === null || $parent instanceof ListItem || $parent instanceof DefinitionDescription
            || $parent instanceof Div || $parent instanceof Admonition || $parent instanceof Directive || $parent instanceof Footnote
            || ($parent instanceof BlockQuote && $parent->caption === null);
    }

    /**
     * Whether any block is degraded.
     */
    public function degradesAny(): bool
    {
        return $this->degraded !== [];
    }

    /**
     * Whether the engine degrades `$node`, a block the readonly renderer writes in its place.
     */
    public function degrades(object $node): bool
    {
        return isset($this->degraded[spl_object_id($node)]);
    }

    private function variant(object $node, int $level): int
    {
        $tooDeep = $this->maxNesting !== null && $level > $this->maxNesting && !$node instanceof ListItem;

        return $tooDeep && $this->allowsBlockType($this->blockType($node)) ? 1 : 0;
    }

    /**
     * C2-H-165: a degraded block is reported where it is written, with the variant `admits()` found.
     */
    public function reportBlock(BlockContent $node, RenderLog $log): void
    {
        if ($log->tracking && $node instanceof AstNode) {
            $this->report($node, $this->degraded[spl_object_id($node)] ?? 0, $log);
        }
    }

    private function report(AstNode $node, int $variant, RenderLog $log): void
    {
        $log->loss(
            'profile-construct-degraded',
            'warning',
            ['profile' => $this->name->value, 'construct' => $node->type()->value],
            variant: $variant,
            at: $node,
        );
    }

    /**
     * Marks a snippet definition outside the profile for its report; a degraded block reports for what it holds.
     */
    private function judgeDefinition(SnippetDefinition|SnippetUse $node, int $level, bool $strict, bool $inDegraded): void
    {
        if ($node instanceof SnippetDefinition && !$inDegraded && $this->verdict($node, $level, $strict) === false) {
            $this->degraded[spl_object_id($node)] = $this->variant($node, $level);
        }
    }

    /**
     * True for a node the profile admits, false for a block it degrades, null for what takes the engine path.
     */
    private function verdict(object $node, int $level, bool $strict): ?bool
    {
        // C2-H-166: a list item shares its list's level.
        $tooDeep = $this->maxNesting !== null && $level > $this->maxNesting && !$node instanceof ListItem;
        if ($node instanceof InlineContent && !$node instanceof Comment) {
            return $tooDeep ? null : true;
        }
        if (!$tooDeep && $this->allowsBlockType($this->blockType($node))) {
            return true;
        }
        // C2-H-165: a note definition of a profile without notes is degraded to nothing, its content unread.
        if ($node instanceof Footnote) {
            return false;
        }
        // C2-H-165: a block that writes nothing at its place is reported there, as a degraded block.
        if ($strict && $this->silentlyReported($node)) {
            return $tooDeep ? null : false;
        }
        // C2-H-178: an abbreviation definition writes nothing and is not reported; the other silent kinds are reported.
        if (
            $node instanceof AbbreviationDef || $node instanceof LinkReferenceDefinition || $node instanceof Comment
            || $node instanceof Frontmatter || $node instanceof SnippetDefinition
        ) {
            return $tooDeep ? null : true;
        }

        return $node instanceof ListItem ? null : false;
    }

    /**
     * A degraded block that writes nothing at its place and is still reported (C2-H-165).
     */
    public function reportedSilently(object $node): bool
    {
        return $node instanceof Footnote || $this->silentlyReported($node);
    }

    /**
     * Reports a block that writes nothing at its place once, however often its container is walked.
     */
    public function reportSilent(BlockContent $node, RenderLog $log): void
    {
        $this->silenced ??= new WeakMap();
        if (isset($this->silenced[$node])) {
            return;
        }
        $this->silenced[$node] = true;
        $this->reportBlock($node, $log);
    }

    /**
     * Reports the comments of a paragraph that writes nothing once, however often its container is walked.
     */
    public function reportSilentComments(Paragraph $node, RenderLog $log): void
    {
        $this->silenced ??= new WeakMap();
        if (isset($this->silenced[$node])) {
            return;
        }
        $this->silenced[$node] = true;
        foreach ($node->children as $kid) {
            if ($kid instanceof Comment && !$this->allowsInline($kid)) {
                $this->report($kid, 0, $log);
            }
        }
    }

    private function silentlyReported(object $node): bool
    {
        return $node instanceof Comment || $node instanceof LinkReferenceDefinition || $node instanceof Frontmatter
            || $node instanceof CitationDefinition || $node instanceof SnippetDefinition;
    }

    /**
     * A captioned paragraph, code block or quote is a `figure`.
     */
    private function blockType(object $node): string
    {
        $captioned = ($node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote)
            && $node->caption !== null;

        return $captioned ? 'figure' : ($node instanceof AstNode ? $node->type()->value : '');
    }

    private function allowsBlockType(string $type): bool
    {
        return ($this->allowedBlock === null || isset($this->allowedBlock[$type])) && !isset($this->deniedBlock[$type]);
    }

    private function allowsInlineType(string $type): bool
    {
        return ($this->allowedInline === null || isset($this->allowedInline[$type])) && !isset($this->deniedInline[$type]);
    }

    /**
     * C2-H-167: an autolink is admitted where `link` is.
     */
    public function allowsInline(InlineContent $node): bool
    {
        if ($node instanceof Autolink && $this->links) {
            return !isset($this->deniedInline[NodeType::Autolink->value]);
        }

        return $this->allowsInlineType($node->type()->value);
    }

    /**
     * C2-H-160: whether a link to `$url` writes its text, as the `comment` profile does where the URL policy denies
     * the destination; the caller reports the denied destination.
     */
    public function writesAsText(string $url, Options $o): bool
    {
        return $this->deniedLinksAsText && !UrlPolicy::passes($url, $o);
    }

    /**
     * InlineRenderer::profileInlines(): each node the profile does not admit is written as its text (C2-H-165).
     *
     * @param \MarkupCarve\Carve\Html\Typed\TypedInlineRenderer $inline
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function inlines(TypedInlineRenderer $inline, array $nodes, bool $nested): string
    {
        $comments = false;
        foreach ($nodes as $node) {
            if ($node instanceof Comment) {
                $comments = true;

                break;
            }
        }
        if (!$comments) {
            $out = '';
            foreach ($nodes as $node) {
                $out .= $this->inline($inline, $node);
            }

            return $out;
        }
        // A use's copy joins the lines that C2-H-069 judges.
        if ($inline->snippets?->holds($nodes) === true) {
            throw new UnsupportedNode();
        }
        $out = '';
        foreach ($inline->dropCommentLineBreaks($nodes, $nested, $this) as $node) {
            try {
                $out .= $this->inline($inline, $node);
            } catch (CommentInList) {
                // A comment writes nothing, reported where the profile does not admit it.
            }
        }

        return $out;
    }

    /**
     * C2-H-069: a comment writes nothing; one the profile does not admit is reported (C2-H-165).
     */
    public function comment(TypedInlineRenderer $inline, Comment $node): string
    {
        try {
            return $this->inline($inline, $node);
        } catch (CommentInList) {
            return '';
        }
    }

    /**
     * One inline node under the profile.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\CommentInList
     */
    public function inline(TypedInlineRenderer $inline, InlineContent $node): string
    {
        if ($node instanceof SnippetUse || $this->allowsInline($node)) {
            return match (true) {
                $node instanceof Text => Escape::text($node->value),
                $node instanceof SoftBreak => $inline->softBreak,
                default => $inline->other($node),
            };
        }
        if ($inline->log->tracking && $node instanceof AstNode) {
            $this->report($node, 0, $inline->log);
        }
        // A comment writes nothing either way, and the breaks beside it go as C2-H-069 says.
        if ($node instanceof Comment) {
            throw new CommentInList();
        }

        return Escape::text($this->text($node, $inline->plain, $inline));
    }

    /**
     * C2-H-165: the plain text a degraded inline node writes, before escaping; a cross-reference reads its target's
     * text through `$inline`.
     */
    public function text(InlineContent $node, TypedPlainText $plain, ?TypedInlineRenderer $inline = null): string
    {
        return match (true) {
            $node instanceof Text, $node instanceof Code, $node instanceof LiteralInline, $node instanceof Math,
            $node instanceof RawInline => $node->value,
            $node instanceof SoftBreak, $node instanceof HardBreak => ' ',
            $node instanceof NonBreakingSpace => "\u{00A0}",
            $node instanceof Comment, $node instanceof CriticComment, $node instanceof CaptionNumber => '',
            default => $this->namedText($node, $plain, $inline),
        };
    }

    /**
     * C2-H-165: the text of a node that names, marks or points somewhere, behind the sign of its kind.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function namedText(InlineContent $node, TypedPlainText $plain, ?TypedInlineRenderer $inline): string
    {
        return match (true) {
            $node instanceof Symbol => ':' . $node->name . ':',
            $node instanceof Mention => '@' . $node->target,
            $node instanceof Tag => '#' . $node->name,
            $node instanceof Abbreviation => $node->key,
            $node instanceof FootnoteRef => '[^' . $node->key . ']',
            $node instanceof Image => '[img: ' . ($node->alt ?? '') . ']',
            $node instanceof SmartPunctuation => $plain->of([$node]),
            $node instanceof Autolink => $node->text ?? $node->href,
            $node instanceof Xref => ($inline ?? throw new UnsupportedNode())->xrefText($node),
            default => $this->childrenText($node, $plain, $inline),
        };
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function childrenText(InlineContent $node, TypedPlainText $plain, ?TypedInlineRenderer $inline): string
    {
        if (
            !$node instanceof Emphasis && !$node instanceof Strong && !$node instanceof Delete && !$node instanceof Insert
            && !$node instanceof Highlight && !$node instanceof Strike && !$node instanceof Subscript
            && !$node instanceof Superscript && !$node instanceof Underline && !$node instanceof SmallCaps
            && !$node instanceof Span && !$node instanceof Link && !$node instanceof InlineFootnote
            && !($node instanceof InlineExtension && !str_contains($node->name, '.'))
        ) {
            throw new UnsupportedNode();
        }
        $out = '';
        foreach ($node->children as $kid) {
            $out .= $this->text($kid, $plain, $inline);
        }

        return $out;
    }
}

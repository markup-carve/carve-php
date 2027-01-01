<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * C2-H-219, C2-H-165: a tree in the form its profile writes it, for the array-backed diff path. DiffProfileForm is the
 * same view on readonly nodes.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
final class DiffProfileView
{
    /**
     * @var list<string>
     */
    private const BLOCK_PARENTS = [
        NodeType::ListItem->value, NodeType::DefinitionDescription->value, NodeType::BlockQuote->value,
        NodeType::Div->value, NodeType::Admonition->value, NodeType::Directive->value, NodeType::Footnote->value,
        NodeType::IncludeNode->value,
    ];

    /**
     * @var list<string>
     */
    private const UNWRITTEN = [NodeType::Comment->value, NodeType::SoftBreak->value, NodeType::HardBreak->value];

    private readonly Profile $profile;

    private readonly TaskName $taskName;

    private readonly DiffTaskLabels $taskLabels;

    private RenderState $state;

    /**
     * Whether an inline node was found whose loss counts for `strictLosses` (C2-H-204).
     */
    private bool $lost = false;

    public function __construct(private readonly EngineOptions $opts)
    {
        $this->profile = new Profile($opts->profile, new RenderLog(), $opts);
        $this->taskName = new TaskName($opts);
        $this->taskLabels = new DiffTaskLabels();
    }

    /**
     * @phpstan-return DiffNode
     *
     * @param \MarkupCarve\Carve\Node $view
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     *
     * @return array<string, Json>
     */
    public function of(Node $view): array
    {
        $this->taskName->declare($view);
        $this->profile->measure($view);
        $this->state = new RenderState($view, $this->opts, $this->profile);
        $this->profile->renderState = $this->state;
        $doc = clone $view;
        $doc->children = $this->blocks($view->children ?? []);
        if ($this->lost && $this->opts->strictLosses) {
            // C2-H-130: the fragments no longer hold the nodes that are lost.
            throw new CarveRenderError();
        }

        $value = DeepJson::decode(Engine::encodeTree($doc), true);
        DiffRenderer::validateNode($value);
        $this->taskLabels->embed($doc, $value);

        return $value;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $blocks
     *
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function blocks(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (!HtmlRenderer::visible($block)) {
                $out[] = $block;

                continue;
            }
            if (!$this->profile->allowsBlock($block, 0)) {
                $paragraphs = array_map($this->paragraph(...), $this->profile->degradedParagraphs($block));
                array_push($out, ...($paragraphs === [] ? [$block] : $paragraphs));

                continue;
            }
            $out[] = $this->container($block);
        }

        return $out;
    }

    private function container(Node $node): Node
    {
        $copy = clone $node;
        $caption = $node->caption();
        if ($caption !== null) {
            $copy->f['caption'] = $this->container($caption);
        }
        $title = $node->titleNode();
        if ($title !== null) {
            $copy->f['title'] = clone $title;
            $copy->f['title']->children = $this->inlines($title->children ?? [], false, false);
        }
        if ($node->children === null) {
            return $copy;
        }
        if (isset(Node::INLINE_PARENTS[$node->type])) {
            $copy->children = $this->inlines($node->children, false, false);
            $this->dropRole($copy);

            return $copy;
        }
        if (!in_array($node->type, self::BLOCK_PARENTS, true)) {
            $copy->children = array_map($this->container(...), $node->children);

            return $copy;
        }
        $copy->children = $this->blocks($node->children);
        if ($node->type === NodeType::ListItem->value && isset($node->f['task'])) {
            $copy->layout['diffTaskName'] = $this->taskLabels->name($node, $this->taskName);
        }

        return $copy;
    }

    /**
     * A lone image the profile writes as text is no image paragraph.
     */
    private function dropRole(Node $paragraph): void
    {
        foreach ($paragraph->children ?? [] as $child) {
            if ($child->type === NodeType::Image->value || $child->type === NodeType::Math->value) {
                return;
            }
        }
        unset($paragraph->f['role']);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param bool $nested Whether the list is in an inline node.
     * @param bool $linked Whether it is in a link that writes its anchor.
     *
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function inlines(array $nodes, bool $nested, bool $linked): array
    {
        $out = [];
        foreach ($this->withoutComments($nodes, $nested) as $node) {
            $refused = !$linked && $this->refuses($node);
            if ($refused || ($node->type !== NodeType::Comment->value && !$this->profile->allowsInline($node))) {
                $this->lose($refused ? DiagnosticCode::DestinationDenied : DiagnosticCode::ProfileConstructDegraded);
                array_push($out, ...$this->texts($refused ? [$node] : $this->leaves($node)));

                continue;
            }
            $copy = clone $node;
            if ($node->children !== null) {
                $link = $linked || ($node->type === NodeType::Link->value && !$this->isUnresolved($node));
                $copy->children = $this->inlines($node->children, true, $link);
            }
            $out[] = $copy;
        }

        return $out;
    }

    /**
     * C2-H-019, C2-H-069: the nodes without the comments the profile leaves out and the breaks beside them; a list of
     * comments and breaks alone stays, as it writes nothing.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param bool $nested
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function withoutComments(array $nodes, bool $nested): array
    {
        $comment = null;
        $written = $nested;
        foreach ($nodes as $node) {
            $comment = $node->type === NodeType::Comment->value ? $node : $comment;
            $written = $written || !in_array($node->type, self::UNWRITTEN, true);
        }
        if ($comment === null || !$written || $this->profile->allowsInline($comment)) {
            return $nodes;
        }
        $this->lose(DiagnosticCode::ProfileConstructDegraded);

        return array_filter(
            InlineRenderer::dropCommentLineBreaks($nodes, $nested, $this->profile),
            static fn (Node $node): bool => $node->type !== NodeType::Comment->value,
        );
    }

    private function lose(DiagnosticCode $code): void
    {
        $this->lost = $this->lost || !isset($this->opts->allowLosses[$code->value]);
    }

    /**
     * C2-H-163: whether a link outside any other writes its text because its destination is denied.
     */
    private function refuses(Node $node): bool
    {
        if ($this->opts->profile !== RenderProfile::Comment) {
            return false;
        }
        $link = $node->type === NodeType::Link->value && !$this->isUnresolved($node);

        return ($link || $node->type === NodeType::Autolink->value)
            && !UrlPolicy::passes(PlainText::str($node->f['href'] ?? ''), $this->opts);
    }

    /**
     * C2-H-085, C2-H-177: whether a link writes its spelling.
     */
    private function isUnresolved(Node $link): bool
    {
        $key = $link->f['key'] ?? null;
        if (!is_string($key)) {
            return false;
        }

        return !is_string($link->f['href'] ?? null) || (!$this->profile->allowsBlockType(NodeType::Heading->value)
            && $link->linkDefinition === null && !isset($this->state->linkDefs[$key]));
    }

    /**
     * The nodes whose texts make the text of `$node`: the node itself, or those around the footnote references in it.
     *
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function leaves(Node $node): array
    {
        if ($node->type === NodeType::FootnoteRef->value || $node->children === null || isset($node->f['fallback'])) {
            return [$node];
        }
        $out = [];
        $references = false;
        foreach ($node->children as $child) {
            $below = $this->leaves($child);
            $references = $references || $below !== [$child] || $child->type === NodeType::FootnoteRef->value;
            array_push($out, ...$below);
        }

        return $references ? $out : [$node];
    }

    /**
     * The texts of `$leaves`, with a bare reference for each footnote reference: its mark is compared on its own.
     *
     * @param list<\MarkupCarve\Carve\Node> $leaves
     *
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function texts(array $leaves): array
    {
        $out = [];
        $text = '';
        foreach ($leaves as $leaf) {
            if ($leaf->type !== NodeType::FootnoteRef->value) {
                $text .= $this->profile->textOf($leaf);

                continue;
            }
            if ($text !== '') {
                $out[] = $this->text($text);
                $text = '';
            }
            $reference = new Node($leaf->type);
            $reference->f = array_intersect_key($leaf->f, ['key' => true, 'namespace' => true]);
            $out[] = $reference;
        }
        if ($text !== '') {
            $out[] = $this->text($text);
        }

        return $out;
    }

    private function text(string $value): Node
    {
        $text = new Node(NodeType::Text->value);
        $text->f['value'] = $value;

        return $text;
    }

    private function paragraph(string $escaped): Node
    {
        $children = [];
        $lines = preg_split('~<br\s*/?>\n~', $escaped);
        foreach ($lines === false ? [$escaped] : $lines as $line) {
            if ($children !== []) {
                $children[] = new Node('hard_break');
            }
            $children[] = $this->text(html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return new Node('paragraph', $children);
    }
}

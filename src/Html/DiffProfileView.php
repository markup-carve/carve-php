<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Node;

/**
 * The blocks a profile writes, used for alignment on the array-backed diff path.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
final readonly class DiffProfileView
{
    private Profile $profile;

    private TaskName $taskName;

    private DiffTaskLabels $taskLabels;

    public function __construct(private EngineOptions $opts)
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
     * @return array<string, Json>
     */
    public function of(Node $view): array
    {
        $this->taskName->declare($view);
        $this->profile->measure($view);
        $this->profile->renderState = new RenderState($view, $this->opts, $this->profile);
        $doc = clone $view;
        $doc->children = $this->blocks($view->children ?? []);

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
                $paragraphs = $this->profile->degradedParagraphs($block);
                if ($paragraphs !== []) {
                    foreach ($paragraphs as $paragraph) {
                        $out[] = $this->paragraph($paragraph);
                    }

                    continue;
                }
            }
            $out[] = $this->container($block);
        }

        return $out;
    }

    private function container(Node $node): Node
    {
        if ($node->children === null) {
            return $node;
        }
        if ($node->type === NodeType::ListNode->value || $node->type === NodeType::DefinitionList->value) {
            $copy = clone $node;
            $copy->children = array_map($this->container(...), $node->children);

            return $copy;
        }
        if (
            in_array(
                $node->type,
                [
                    NodeType::ListItem->value, NodeType::DefinitionDescription->value, NodeType::BlockQuote->value,
                    NodeType::Div->value, NodeType::Admonition->value, NodeType::Directive->value, NodeType::Footnote->value,
                ],
                true,
            )
        ) {
            $copy = clone $node;
            $copy->children = $this->blocks($node->children);
            if ($node->type === NodeType::ListItem->value && isset($node->f['task'])) {
                $copy->layout['diffTaskName'] = $this->taskLabels->name($node, $this->taskName);
            }

            return $copy;
        }

        return $node;
    }

    private function paragraph(string $escaped): Node
    {
        $children = [];
        $lines = preg_split('~<br\s*/?>\n~', $escaped);
        foreach ($lines === false ? [$escaped] : $lines as $line) {
            if ($children !== []) {
                $children[] = new Node('hard_break');
            }
            $text = new Node('text');
            $text->f['value'] = html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $children[] = $text;
        }

        return new Node('paragraph', $children);
    }
}

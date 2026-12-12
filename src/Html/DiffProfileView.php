<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Node;

/**
 * The blocks a profile writes, used for alignment on the array-backed diff path.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 *
 * @internal
 */
final readonly class DiffProfileView
{
    private function __construct(private Profile $profile, private TaskName $taskName)
    {
    }

    /**
     * @phpstan-return DiffNode
     *
     * @param \MarkupCarve\Carve\Node $view
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    public static function of(Node $view, array $options): array
    {
        $opts = EngineOptions::from($options, ['parse', 'resolve', 'render']);
        $profile = new Profile($opts->profile, new RenderLog(), $opts);
        $profile->measure($view);
        $profile->renderState = new RenderState($view, $opts, $profile);
        $form = new self($profile, new TaskName($opts));
        $doc = clone $view;
        $doc->children = $form->blocks($view->children ?? []);

        $value = json_decode(Engine::encodeTree($doc), true, 512, JSON_THROW_ON_ERROR);
        DiffRenderer::validateNode($value);
        DiffTaskLabels::embed($doc, $value);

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
                        $out[] = self::paragraph($paragraph);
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
        if ($node->type === 'list' || $node->type === 'definition_list') {
            $copy = clone $node;
            $copy->children = array_map($this->container(...), $node->children);

            return $copy;
        }
        if (
            in_array(
                $node->type,
                ['list_item', 'definition_description', 'block_quote', 'div', 'admonition', 'directive', 'footnote'],
                true,
            )
        ) {
            $copy = clone $node;
            $copy->children = $this->blocks($node->children);
            if ($node->type === 'list_item' && isset($node->f['task'])) {
                $copy->layout['diffTaskName'] = DiffTaskLabels::name($node, $this->taskName);
            }

            return $copy;
        }

        return $node;
    }

    private static function paragraph(string $escaped): Node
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

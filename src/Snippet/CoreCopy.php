<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Extension\SemanticSpan;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use function in_array;

/**
 * C2-X-022: a snippet copy the engine places in a fallback, with each extension node as its core content, as
 * `Extension\View\CoreFallback` gives it for readonly nodes. The nodes of the copy are changed in place, so they keep
 * what the expansion recorded on them.
 *
 * @internal
 */
final class CoreCopy
{
    /**
     * @var array<string, true>
     */
    private const SPAN_FIELDS = ['attrs' => true, 'lang' => true, 'dir' => true];

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function of(array $nodes): array
    {
        $out = [];
        $lowers = false;
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::InlineExtension) {
                $lowers = true;
                array_push($out, ...$this->extension($node));

                continue;
            }
            Expander::eachList($node, function (array &$list): void {
                $list = $this->of($list);
            });
            $out[] = $node;
        }
        if ($lowers && !$this->isVisible($out)) {
            $text = Node::of(NodeType::Text);
            $text->f['value'] = '';
            $out[] = $text;
        }

        return $out;
    }

    /**
     * @return array<\MarkupCarve\Carve\Node>
     */
    private function extension(Node $node): array
    {
        $name = PlainText::str($node->f['name'] ?? '');
        $qualified = str_contains($name, '.');
        $content = $this->of($qualified ? $node->fallbackNodes() : $node->children ?? []);
        $fields = array_intersect_key($node->f, self::SPAN_FIELDS);
        if ($qualified && $fields === []) {
            return $content;
        }
        $attrs = $node->attrs() ?? new Attrs();
        if (!$qualified) {
            array_unshift($attrs->classes, 'ext-' . $name);
        }
        $this->keepPlainPairs($attrs);
        $node->type = NodeType::Span->value;
        $node->kind = NodeType::Span;
        $node->children = $content;
        $node->f = ['attrs' => $attrs] + $fields;

        return [$node];
    }

    /**
     * C2-H-075: a span reads a semantic key such as `abbr` as an element; the uppercase key stays an attribute.
     */
    private function keepPlainPairs(Attrs $attrs): void
    {
        foreach ($attrs->pairs as $i => [$key, $value]) {
            if (in_array($key, array_column(SemanticSpan::KEYS, 0), true)) {
                $attrs->pairs[$i] = [strtoupper($key), $value];
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    private function isVisible(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node->kind !== NodeType::Comment && $node->kind !== NodeType::SoftBreak && $node->kind !== NodeType::HardBreak) {
                return true;
            }
        }

        return false;
    }
}

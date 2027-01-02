<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;

/**
 * Mark a whole item or description in the layout its renderer writes.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
final readonly class DiffWholeItem
{
    public function __construct(private DiffMarkup $markup)
    {
    }

    /**
     * C2-H-133: an unexpanded include without a caption is laid out as a paragraph.
     *
     * @phpstan-param DiffNode|null $node
     *
     * @param array<string, Json>|null $node
     */
    public function leads(?array $node): bool
    {
        $type = $node['type'] ?? null;

        return $type === NodeType::Paragraph->value || ($type === NodeType::IncludeNode->value && !isset($node['caption']));
    }

    /**
     * Whether a paragraph of an image or equation alone has attributes, which its text has no element for.
     *
     * @phpstan-param DiffNode $paragraph
     *
     * @param array<string, Json> $paragraph
     */
    public function losesAttributes(array $paragraph): bool
    {
        return isset($paragraph['role']) && (isset($paragraph['attrs']) || isset($paragraph['lang']) || isset($paragraph['dir']));
    }

    /**
     * Whether the render writes something at the place of a block.
     *
     * @phpstan-param DiffNode $block
     *
     * @param array<string, Json> $block
     */
    public function writes(array $block): bool
    {
        $types = array_column($block['children'] ?? [], 'type');
        $children = array_map(static fn (string $type): Node => new Node($type), $types);

        return HtmlRenderer::visible(new Node($block['type'], $children));
    }

    /**
     * The blocks that the render writes.
     *
     * @param list<DiffNode> $blocks
     *
     * @return list<DiffNode>
     */
    public function shown(array $blocks): array
    {
        return array_values(array_filter($blocks, $this->writes(...)));
    }

    /**
     * The text of a caption that writes one paragraph; null for other blocks.
     *
     * @param list<DiffNode> $blocks
     *
     * @return list<DiffNode>|null
     */
    public function captionText(array $blocks): ?array
    {
        return count($blocks) === 1 && $blocks[0]['type'] === NodeType::Paragraph->value && !isset($blocks[0]['caption'])
            ? $blocks[0]['children'] ?? [] : null;
    }

    /**
     * The text of a cell that holds one paragraph of its own; null for other blocks.
     *
     * @phpstan-param DiffNode $cell
     *
     * @param array<string, Json> $cell
     *
     * @return list<DiffNode>|null
     */
    public function cellText(array $cell): ?array
    {
        $blocks = $cell['children'] ?? [];
        $paragraph = in_array($blocks[0]['type'] ?? null, [NodeType::Paragraph->value, NodeType::CellParagraph->value], true);

        return $paragraph && count($blocks) === 1 && !isset($blocks[0]['caption']) ? $blocks[0]['children'] ?? null : null;
    }

    /**
     * @phpstan-param \Closure(DiffNode, bool=, bool=, bool=): string $fragment
     *
     * @param string $kind
     * @param list<DiffNode> $children
     * @param string $html
     * @param \Closure $fragment
     */
    public function mark(string $kind, array $children, string $html, Closure $fragment): string
    {
        if (!preg_match('/^<(li|dd)\b[^>]*>/', $html, $open)) {
            return $this->markup->withInside($html, $this->markup->mark($kind, $this->markup->inside($html)));
        }
        $lead = substr($html, strlen($open[0]));
        $control = preg_match('/^<input\b[^>]*>/', $lead, $input) ? $input[0] : '';
        $lead = ltrim(substr($lead, strlen($control)), ' ');
        $first = $control === '' ? '' : $this->markup->mark($kind, $control . ' ');
        $head = $children[0] ?? null;
        $onLine = $this->leads($head) && $lead !== '' && !str_starts_with($lead, "\n");
        if ($onLine) {
            $paragraph = $this->leadParagraph($children, $lead, $open[1], $kind === 'old', $fragment);
            if (preg_match('~^(<p\b[^>]*>)(.*?)</p>~s', $paragraph, $parts)) {
                $first = preg_match('/^<p[\s>]/', $lead)
                    ? $first . $parts[1] . $this->markup->mark($kind, $parts[2]) . '</p>'
                    : $this->markup->mark($kind, ($control === '' ? '' : $control . ' ') . $parts[2]);
            } else {
                $onLine = false;
            }
        }
        $rest = [];
        foreach (array_slice($children, $onLine ? 1 : 0) as $child) {
            $block = $this->markup->mark($kind, $fragment($child, $kind === 'old', false, true), true);
            if ($block !== '') {
                $rest[] = $block;
            }
        }
        $body = implode("\n", $rest);

        return $open[0] . $first . ($body === '' ? '' : "\n" . $this->markup->indent($body, 1) . "\n")
            . '</' . $open[1] . '>';
    }

    /**
     * @phpstan-param \Closure(DiffNode, bool=, bool=, bool=): string $fragment
     *
     * @param list<DiffNode> $children
     * @param string $lead
     * @param string $tag
     * @param bool $deleted
     * @param \Closure $fragment
     */
    private function leadParagraph(array $children, string $lead, string $tag, bool $deleted, Closure $fragment): string
    {
        if (count($children) === 1 && str_ends_with($lead, '</' . $tag . '>')) {
            $text = substr($lead, 0, -strlen($tag) - 3);

            return preg_match('/^<p[\s>]/', $text) ? $text : '<p>' . $text . '</p>';
        }

        return $fragment($children[0], $deleted, false, true);
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;

/**
 * C2-H-220: the blocks of a list item or description in the layout render gives that element, the tight lead on the
 * opening line, the other blocks one step in and the closing tag on its own line.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 *
 * @internal
 */
final readonly class DiffItemBlocks
{
    /**
     * @var string
     */
    private const LEAD_PARAGRAPH = '~^(<p\b[^>]*>)(.*?)</p>(?:\n|$)~s';

    /**
     * @phpstan-param \Closure(DiffNode, bool): string $fragment
     * @phpstan-param \Closure(list<DiffNode>, list<DiffNode>): string $blockSteps
     *
     * @param \Closure $fragment A block of the old (`true`) or after tree, rendered as it is inside an item: without
     *   heading sections.
     * @param \Closure $blockSteps The paired block children, one per line.
     */
    private DiffLayout $layout;

    public function __construct(private Closure $fragment, private Closure $blockSteps)
    {
        $this->layout = new DiffLayout();
    }

    /**
     * A paired item or description: its blocks aligned and compared, in the after element's layout.
     *
     * @phpstan-param list<DiffNode> $a
     * @phpstan-param list<DiffNode> $b
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     * @param string $html
     */
    public function paired(array $a, array $b, string $html): string
    {
        if (!preg_match('/^<(li|dd)\b[^>]*>/', $html, $open)) {
            return $html;
        }
        [$control, $lead] = $this->head($html, $open[0]);
        $tight = ($b[0]['type'] ?? null) === 'paragraph' && !str_starts_with($lead, "\n") && !preg_match('/^<p[\s>]/', $lead);
        $rest = ($this->blockSteps)($a, $b);
        $first = '';
        if ($tight && preg_match(self::LEAD_PARAGRAPH, $rest, $paragraph)) {
            $first = $paragraph[2];
            $rest = substr($rest, strlen($paragraph[0]));
        }
        if ($control !== '') {
            if ($first !== '' || !str_starts_with($rest, '<p')) {
                $first = $control . ' ' . $first;
            } elseif (preg_match('/^<p\b[^>]*>/', $rest, $tag)) {
                $rest = $tag[0] . $control . ' ' . substr($rest, strlen($tag[0]));
            }
        }

        return $this->element($open, $first, $rest);
    }

    /**
     * A whole inserted or deleted item or description (carve#7966): the checkbox and tight lead marked inline on the
     * opening line, each other block in its own block marker one step in.
     *
     * @phpstan-param list<DiffNode> $children
     *
     * @param string $kind
     * @param array<mixed> $children
     * @param string $html
     */
    public function marked(string $kind, array $children, string $html): string
    {
        if (!preg_match('/^<(li|dd)\b[^>]*>/', $html, $open)) {
            return DiffMarkup::withInside($html, DiffMarkup::mark($kind, DiffMarkup::inside($html)));
        }
        [$control, $lead] = $this->head($html, $open[0]);
        $checkbox = $control === '' ? '' : $control . ' ';
        // Text on the opening line is a paragraph, authored or degraded by the profile (C2-H-007, C2-H-165).
        $tight = $lead !== '' && !str_starts_with($lead, "\n");
        $blocks = $this->renderedBlocks($lead, $open[1], count($children), $tight)
            ?? array_map(fn (array $child): string => ($this->fragment)($child, $kind === 'old'), $children);
        $found = $tight && preg_match(self::LEAD_PARAGRAPH, $blocks[0] ?? '', $paragraph);
        $first = DiffMarkup::mark($kind, $checkbox);
        if ($found) {
            $first = preg_match('/^<p[\s>]/', $lead)
                ? $first . $paragraph[1] . DiffMarkup::mark($kind, $paragraph[2]) . '</p>'
                : DiffMarkup::mark($kind, $checkbox . $paragraph[2]);
        }
        $rest = [];
        foreach (array_slice($blocks, $found ? 1 : 0) as $block) {
            if ($block !== '') {
                $rest[] = DiffMarkup::mark($kind, $block, true);
            }
        }

        return $this->element($open, $first, implode("\n", $rest));
    }

    /**
     * The blocks `render` wrote in the element, each at the element's column, the tight lead first as its paragraph.
     * They keep what the element's depth decides, such as a profile's nesting limit (C2-H-165). Null when they do not
     * line up one to one with the children; the children are then rendered one by one.
     *
     * @return array<string>|null
     */
    private function renderedBlocks(string $lead, string $tag, int $count, bool $tight): ?array
    {
        if (!str_ends_with($lead, '</' . $tag . '>')) {
            return null;
        }
        $text = [];
        $blocks = [];
        $depth = 0;
        foreach (explode("\n", substr($lead, 0, -strlen($tag) - 3)) as $line) {
            if ($depth === 0 && preg_match('~^  <[^/]~', $line)) {
                $blocks[] = $line;
            } elseif ($blocks === []) {
                $text[] = $line;
            } elseif ($line !== '') {
                $blocks[count($blocks) - 1] .= "\n" . $line;
            }
            $depth += $this->layout->depthChange($line);
        }
        $text = implode("\n", $text);
        if ($tight) {
            array_unshift($blocks, preg_match('/^<p[\s>]/', $text) ? $text : '<p>' . $text . '</p>');
        } elseif ($text !== '') {
            return null;
        }

        return $depth === 0 && count($blocks) === $count
            ? array_map(static fn (string $block): string => DiffMarkup::indent($block, -1), $blocks) : null;
    }

    /**
     * The task checkbox after the opening tag, and what follows it.
     *
     * @return array{string, string}
     */
    private function head(string $html, string $open): array
    {
        $control = preg_match('/^<input\b[^>]*>/', substr($html, strlen($open)), $input) ? $input[0] : '';
        $lead = substr($html, strlen($open) + strlen($control));

        return [$control, str_starts_with($lead, ' ') ? substr($lead, 1) : $lead];
    }

    /**
     * @param array<string> $open The opening tag and the element name.
     * @param string $first
     * @param string $rest
     */
    private function element(array $open, string $first, string $rest): string
    {
        return $open[0] . $first . ($rest === '' ? '' : "\n" . DiffMarkup::indent($rest, 1) . "\n") . '</' . $open[1] . '>';
    }
}

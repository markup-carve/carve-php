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
    public function __construct(private Closure $fragment, private Closure $blockSteps)
    {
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
        $deleted = $kind === 'old';
        $found = ($children[0]['type'] ?? null) === 'paragraph' && $lead !== '' && !str_starts_with($lead, "\n")
            && preg_match(self::LEAD_PARAGRAPH, $this->leadHtml($children, $lead, $open[1], $deleted), $paragraph);
        $first = DiffMarkup::mark($kind, $checkbox);
        if ($found) {
            $first = preg_match('/^<p[\s>]/', $lead)
                ? $first . $paragraph[1] . DiffMarkup::mark($kind, $paragraph[2]) . '</p>'
                : DiffMarkup::mark($kind, $checkbox . $paragraph[2]);
        }
        $rest = [];
        foreach (array_slice($children, $found ? 1 : 0) as $child) {
            $block = DiffMarkup::mark($kind, ($this->fragment)($child, $deleted), true);
            if ($block !== '') {
                $rest[] = $block;
            }
        }

        return $this->element($open, $first, implode("\n", $rest));
    }

    /**
     * The lead paragraph as `<p>` HTML. An element whose only block is that paragraph already holds it, so it is not
     * rendered again.
     *
     * @phpstan-param non-empty-list<DiffNode> $children
     *
     * @param array<mixed> $children
     * @param string $lead
     * @param string $tag
     * @param bool $deleted
     */
    private function leadHtml(array $children, string $lead, string $tag, bool $deleted): string
    {
        if (count($children) === 1 && str_ends_with($lead, '</' . $tag . '>')) {
            $text = substr($lead, 0, -strlen($tag) - 3);

            return preg_match('/^<p[\s>]/', $text) ? $text : '<p>' . $text . '</p>';
        }

        return ($this->fragment)($children[0], $deleted);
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

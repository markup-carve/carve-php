<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;

/**
 * Mark a whole item or description in the layout its renderer writes.
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 *
 * @internal
 */
final readonly class DiffWholeItem
{
    public function __construct(private DiffMarkup $markup)
    {
    }

    /**
     * @phpstan-param list<DiffNode> $children
     * @phpstan-param \Closure(DiffNode, bool=, bool=, bool=): string $fragment
     *
     * @param string $kind
     * @param array<mixed> $children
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
        $onLine = ($head['type'] ?? null) === 'paragraph' && $lead !== '' && !str_starts_with($lead, "\n");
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
     * @phpstan-param list<DiffNode> $children
     * @phpstan-param \Closure(DiffNode, bool=, bool=, bool=): string $fragment
     *
     * @param array<mixed> $children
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

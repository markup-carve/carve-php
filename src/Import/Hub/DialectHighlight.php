<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Highlight\Mark;
use League\CommonMark\Node\Inline\AdjacentTextMerger;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

/**
 * The released opt-in highlight dialect: an `==x==` pair inside one plain text run becomes a highlight, and an
 * intraword pair the 0.1 importer wrote as `=x=` stays that literal text.
 *
 * @internal
 */
final class DialectHighlight
{
    /**
     * @var string
     */
    private const PAIR = '/(*UCP)==(?!\s)([^=\n]+?)(?<!\s)==/u';

    public function apply(DocumentParsedEvent $event): void
    {
        $parents = [];
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node->firstChild() !== null && ($node->firstChild() instanceof Text || $node->firstChild()->next() !== null)) {
                $parents[] = $node;
            }
        }
        foreach ($parents as $parent) {
            $this->applyRuns($parent);
        }
    }

    private function applyRuns(Node $parent): void
    {
        $skip = $parent instanceof Link && self::isAutolink($parent);
        $run = [];
        $split = false;
        foreach ($parent->children() as $child) {
            if ($child instanceof Text) {
                $run[] = $child;

                continue;
            }
            $skip || self::rewrite($run);
            $run = [];
            if ($child instanceof DialectBoundary) {
                $child->detach();
                $split = true;
            }
        }
        $skip || self::rewrite($run);
        if ($split) {
            AdjacentTextMerger::mergeChildNodes($parent);
        }
    }

    private static function isAutolink(Link $link): bool
    {
        $text = $link->firstChild();
        if (!$text instanceof Text || $text->next() !== null) {
            return false;
        }
        $label = $text->getLiteral();

        return in_array($link->getUrl(), [$label, 'mailto:' . $label, 'http://' . $label], true);
    }

    /**
     * @param array<\League\CommonMark\Node\Inline\Text> $run
     */
    private static function rewrite(array $run): void
    {
        if ($run === []) {
            return;
        }
        $value = '';
        foreach ($run as $text) {
            $value .= $text->getLiteral();
        }
        if (!str_contains($value, '==') || preg_match_all(self::PAIR, $value, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) < 1) {
            return;
        }
        $first = $run[0];
        $start = 0;
        foreach ($matches as $match) {
            [$whole, $at] = $match[0];
            $first->insertBefore(new Text(substr($value, $start, $at - $start)));
            $first->insertBefore(self::pair($value, $whole, $at, $match[1][0]));
            $start = $at + strlen($whole);
        }
        $first->insertBefore(new Text(substr($value, $start)));
        foreach ($run as $text) {
            $text->detach();
        }
    }

    /**
     * The character before byte `$start` and the one from byte `$end` on. A UTF-8 character has at most four bytes, so
     * a pair costs the same wherever it stands in the text.
     *
     * @param string $value
     * @param int $start
     * @param int $end
     */
    public static function flanks(string $value, int $start, int $end): string
    {
        return mb_substr(substr($value, max(0, $start - 4), min(4, $start)), -1) . mb_substr(substr($value, $end, 4), 0, 1);
    }

    private static function pair(string $value, string $whole, int $at, string $body): Node
    {
        if (preg_match('/[\p{L}\p{N}]/u', self::flanks($value, $at, $at + strlen($whole))) === 1) {
            return new Text('=' . $body . '=');
        }
        $mark = new Mark();
        $mark->appendChild(new Text($body));

        return $mark;
    }
}

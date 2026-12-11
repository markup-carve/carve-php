<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\AdjacentTextMerger;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

/**
 * Read opt-in caret pairs inside ordinary Markdown text runs.
 *
 * @internal
 */
final class DialectSuperscript
{
    /**
     * @var string
     */
    private const PAIR = '/(*UCP)(?<![{\\[])\^(?![\s\[])([^^\n]+?)(?<![\s\[])\^(?!\})/u';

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
        $skip = $parent instanceof Link && $this->isAutolink($parent);
        $run = [];
        $split = false;
        foreach ($parent->children() as $child) {
            if ($child instanceof Text) {
                $run[] = $child;

                continue;
            }
            if (!$skip) {
                $this->rewrite($run);
            }
            $run = [];
            if ($child instanceof DialectBoundary) {
                $child->detach();
                $split = true;
            }
        }
        if (!$skip) {
            $this->rewrite($run);
        }
        if ($split) {
            AdjacentTextMerger::mergeChildNodes($parent);
        }
    }

    private function isAutolink(Link $link): bool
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
    private function rewrite(array $run): void
    {
        if ($run === []) {
            return;
        }
        $value = '';
        foreach ($run as $text) {
            $value .= $text->getLiteral();
        }
        if (!str_contains($value, '^') || preg_match_all(self::PAIR, $value, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) < 1) {
            return;
        }
        $first = $run[0];
        $start = 0;
        foreach ($matches as $match) {
            [$whole, $at] = $match[0];
            $first->insertBefore(new Text(substr($value, $start, $at - $start)));
            $node = new DialectSuperscriptNode();
            $node->appendChild(new Text($match[1][0]));
            $first->insertBefore($node);
            $start = $at + strlen($whole);
        }
        $first->insertBefore(new Text(substr($value, $start)));
        foreach ($run as $text) {
            $text->detach();
        }
    }
}

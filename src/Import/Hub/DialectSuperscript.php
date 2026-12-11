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
 * Read opt-in caret pairs inside ordinary Markdown text runs.
 *
 * @internal
 */
final class DialectSuperscript
{
    /**
     * @var string
     */
    private const SUP = '(?<![{\\[])\^(?![\s\[])([^^\n]+?)(?<![\s\[])\^(?!\})';

    private readonly string $pair;

    public function __construct(private readonly bool $highlight = false)
    {
        $mark = $highlight ? '==(?!\s)([^=\n]+?)(?<!\s)==' : '(?!)()';
        $this->pair = '/(*UCP)(?:' . $mark . '|' . self::SUP . ')/u';
    }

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
        if ($link->data->get(InlineLinkParser::BRACKETED, false) === true) {
            return false;
        }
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
        if (!str_contains($value, '^') && (!$this->highlight || !str_contains($value, '=='))) {
            return;
        }
        if (preg_match_all($this->pair, $value, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) < 1) {
            return;
        }
        $first = $run[0];
        $start = 0;
        foreach ($matches as $match) {
            [$whole, $at] = $match[0];
            if (!is_string($whole)) {
                continue;
            }
            $first->insertBefore(new Text(substr($value, $start, $at - $start)));
            $mark = is_string($match[1][0]);
            $body = $mark ? $match[1][0] : $match[2][0];
            if (!is_string($body)) {
                continue;
            }
            $flanks = mb_substr(substr($value, 0, $at), -1) . mb_substr(substr($value, $at + strlen($whole)), 0, 1);
            if ($mark && preg_match('/[\p{L}\p{N}]/u', $flanks) === 1) {
                $node = new Text('=' . $body . '=');
            } else {
                $node = $mark ? new Mark() : new DialectSuperscriptNode();
                $node->appendChild(new Text($body));
            }
            $first->insertBefore($node);
            $start = $at + strlen($whole);
        }
        $first->insertBefore(new Text(substr($value, $start)));
        foreach ($run as $text) {
            $text->detach();
        }
    }
}

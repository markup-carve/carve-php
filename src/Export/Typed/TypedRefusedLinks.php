<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-H-163: a refused link or autolink outside any other is its text in the Markdown export, one text with the text beside it.
 *
 * @internal
 */
final class TypedRefusedLinks
{
    /**
     * Object id of a text => the refused links it stands for.
     *
     * @var array<int, array<\MarkupCarve\Carve\Ast\Node\Autolink|\MarkupCarve\Carve\Ast\Node\Link>>
     */
    private array $refused = [];

    public function __construct(private TypedMarkdownRun $run, private TypedMarkdownLeaves $leaves)
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     * @param \MarkupCarve\Carve\Export\Typed\TypedExportProfile $profile
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function asText(array $list, TypedExportProfile $profile): array
    {
        if ($this->run->linkDepth > 0) {
            return $list;
        }
        $out = [];
        $text = null;
        $links = [];
        foreach ($list as $node) {
            $isLink = $node instanceof Autolink || ($node instanceof Link && $this->isResolved($node));
            if ($isLink && $profile->refuses($node)) {
                $links[] = $node;
                if ($text === null) {
                    $last = end($out);
                    $text = $last instanceof Text ? $last->value : '';
                    if ($last instanceof Text) {
                        array_pop($out);
                    }
                }
                $text .= $profile->inlineText($node);
            } elseif ($text !== null && $node instanceof Text) {
                $text .= $node->value;
            } else {
                if ($text !== null) {
                    $out[] = $this->refusedText($text, $links);
                    $text = null;
                    $links = [];
                }
                $out[] = $node;
            }
        }
        if ($text !== null) {
            $out[] = $this->refusedText($text, $links);
        }

        return $out;
    }

    /**
     * @param string $text
     * @param array<\MarkupCarve\Carve\Ast\Node\Autolink|\MarkupCarve\Carve\Ast\Node\Link> $links Reported where the text is written.
     */
    private function refusedText(string $text, array $links): Text
    {
        $node = new Text($text);
        $this->refused[spl_object_id($node)] = $links;
        // The scan of the document reads no text of a code span, which is plain text here.
        $this->run->autolinkCandidates = true;

        return $node;
    }

    public function report(InlineContent $node): void
    {
        if ($this->refused === []) {
            return;
        }
        $id = spl_object_id($node);
        foreach ($this->refused[$id] ?? [] as $link) {
            $this->leaves->linkDestination($link->href ?? '', $link);
        }
        unset($this->refused[$id]);
    }

    private function isResolved(Link $node): bool
    {
        return $node->key === null || $node->href !== null;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088: the texts of an open quoted attribute shape (`{key="{`) before a smart quote. The shape takes that quote as
 * its end until its own quote is escaped, and no parse asks for that escape.
 *
 * @internal
 */
final class AttributeQuotes
{
    /**
     * @var string
     */
    private const QUOTES = '"\'';

    /**
     * @var string
     */
    private const OPEN_VALUE = '/\{[^{}\n]*=["\']/';

    /**
     * The text that opens each of those shapes and the text before its smart quote, by id, in every inline slot below
     * `$nodes`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    public function texts(array $nodes): array
    {
        $texts = [];
        while (($node = array_pop($nodes)) !== null) {
            foreach ($node->slotLists() as $children) {
                $texts += $this->textsOf($children);
                array_push($nodes, ...$children);
            }
        }

        return $texts;
    }

    /**
     * Whether a text below `$nodes` opens a quoted value, with a quote of its own or the smart quote behind it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public function opensIn(array $nodes): bool
    {
        while (($node = array_pop($nodes)) !== null) {
            foreach ($node->slotLists() as $children) {
                foreach ($children as $at => $child) {
                    $next = $children[$at + 1] ?? null;
                    $sign = $next?->kind === NodeType::SmartPunctuation ? (string)$next->string('source') : '';
                    if ($child->kind === NodeType::Text && preg_match(self::OPEN_VALUE, $child->value . $sign) === 1) {
                        return true;
                    }
                }
                array_push($nodes, ...$children);
            }
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    private function textsOf(array $children): array
    {
        $texts = [];
        $open = [];
        foreach ($children as $at => $child) {
            if ($child->kind === NodeType::Text) {
                $open = $this->openAfter($child, $open);

                continue;
            }
            $sign = $child->kind === NodeType::SmartPunctuation ? (string)$child->string('source') : '';
            if (!isset($open[$sign])) {
                continue;
            }
            foreach ([$open[$sign], $children[$at - 1]] as $text) {
                if ($text->kind === NodeType::Text) {
                    $texts[spl_object_id($text)] = $text;
                }
            }
            unset($open[$sign]);
        }

        return $texts;
    }

    /**
     * The texts whose last quote opens a value, by that quote, behind `$text`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param array<string, \MarkupCarve\Carve\Writer\Check\Node> $open
     *
     * @return array<string, \MarkupCarve\Carve\Writer\Check\Node>
     */
    private function openAfter(Node $text, array $open): array
    {
        $value = $text->value ?? '';
        foreach (str_split(self::QUOTES) as $quote) {
            $at = strrpos($value, $quote);
            if ($at === false) {
                continue;
            }
            unset($open[$quote]);
            if ($this->opensValue($value, $at)) {
                $open[$quote] = $text;
            }
        }

        return $open;
    }

    private function opensValue(string $value, int $at): bool
    {
        $head = substr($value, 0, $at);
        $brace = strrpos($head, '{');

        return $brace !== false && str_ends_with($head, '=') && strpbrk(substr($head, $brace), "}\n") === false;
    }
}

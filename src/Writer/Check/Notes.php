<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * Internal engine type.
 *
 * @internal
 */
final class Notes
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public static function earlyTextNoteClosers(WriterState $w, array $roots): array
    {
        $found = [];
        $pending = $roots;
        while (($node = array_pop($pending)) !== null) {
            $children = $node->children();
            self::scanTextNoteClosers($w, $children, $found);
            array_push($pending, ...$children);
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $found
     */
    private static function scanTextNoteClosers(WriterState $w, array $children, array &$found): void
    {
        $hasCaretLink = false;
        foreach ($children as $child) {
            if (self::caretLink($child)) {
                $hasCaretLink = true;

                break;
            }
        }
        if (!$hasCaretLink) {
            return;
        }
        $depth = 0;
        $closers = [];
        foreach ($children as $child) {
            if ($child->kind === NodeType::Text) {
                $value = $child->value ?? '';
                for ($at = 0, $n = strlen($value); $at < $n; $at++) {
                    if ($depth === 0 && substr($value, $at, 2) === '^[') {
                        $depth = 1;
                        $closers = [];
                        $at++;
                    } elseif ($depth > 0 && $value[$at] === '[') {
                        $depth++;
                    } elseif ($depth === 1 && $value[$at] === ']') {
                        $closers[] = new Escape($child, $at);
                    } elseif ($depth > 1 && $value[$at] === ']') {
                        $depth--;
                    }
                }
            } elseif (self::caretLink($child) && $closers !== []) {
                array_push($found, ...$closers);
                $form = $child->field('refForm');
                $raw = $w->recordedRaw($child);
                if ($form !== 'collapsed' && $form !== 'shortcut' && ($raw === null || str_starts_with($raw, '[^'))) {
                    $w->caseEightLinks[spl_object_id($child)] = true;
                }
                $closers = [];
                $depth = 0;
            } elseif (!$child->isBreak()) {
                $closers = [];
                $depth = 0;
            }
        }
    }

    private static function caretLink(Node $node): bool
    {
        $children = $node->children();

        return $node->kind === NodeType::Link && count($children) === 1 && $children[0]->kind === NodeType::Text
            && $children[0]->value === '^';
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public static function earlyLoneNoteBrackets(WriterState $w, array $roots): array
    {
        $check = new Check($w);
        $found = [];
        $pending = $roots;
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::InlineFootnote) {
                array_push($found, ...self::earlyNoteOpeners($check, $node));
            }
            $children = $node->children();
            self::priorNoteOpeners($check, $children, $found);
            array_push($pending, ...$children);
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $found
     */
    private static function priorNoteOpeners(Check $check, array $children, array &$found): void
    {
        $open = [];
        foreach ($children as $child) {
            if ($child->kind === NodeType::Text) {
                $value = $child->value ?? '';
                for ($at = 0, $n = strlen($value); $at < $n; $at++) {
                    if (substr($value, $at, 2) === '^[') {
                        $open[] = new Escape($child, $at + 1);
                        $at++;
                    } elseif ($value[$at] === ']' && $open !== []) {
                        array_pop($open);
                    }
                }
            } elseif ($child->kind === NodeType::InlineFootnote && self::earlyNoteOpeners($check, $child) !== []) {
                array_push($found, ...$open);
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private static function earlyNoteOpeners(Check $check, Node $node): array
    {
        if ($node->kind !== NodeType::InlineFootnote) {
            return [];
        }
        $children = $node->children();
        $hasCaret = false;
        foreach ($children as $child) {
            if ($child->kind !== NodeType::Text) {
                return [];
            }
            $hasCaret = $hasCaret || str_contains($child->value ?? '', '^[');
        }
        if (!$hasCaret) {
            return [];
        }
        $open = self::unclosedOpeners($check, $children);
        $first = $open[0] ?? null;
        if ($first === null) {
            return [];
        }
        $before = '';
        foreach ($children as $child) {
            $before .= $child === $first->node ? substr($child->value ?? '', 0, $first->at) : ($child->value ?? '');
            if ($child === $first->node) {
                break;
            }
        }

        return str_contains($before, ']') ? [] : $open;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private static function unclosedOpeners(Check $check, array $children): array
    {
        $open = [];
        foreach ($children as $child) {
            $value = $child->value ?? '';
            for ($at = 0, $n = strlen($value); $at < $n; $at++) {
                $char = $value[$at];
                if (($char !== '[' && $char !== ']') || Compare::isEscaped($check, $child, $at)) {
                    continue;
                }
                if ($char === '[') {
                    $open[] = new Escape($child, $at);
                } else {
                    array_pop($open);
                }
            }
        }

        return $open;
    }
}

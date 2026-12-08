<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\Inline;

/**
 * Pair form decisions for both readonly and decoded group inputs.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait TreeGroupForms
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param string $path
     * @param array<string, true> $open
     * @param array<string, bool> $forms
     */
    public static function markReadonlyForms(WriterState $w, Node $node, string $path, array $open, array &$forms): void
    {
        if ($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong) {
            $id = spl_object_id($node);
            $anyway = PairForm::bracedAnyway($node, isset($open[$node->type]));
            if ($anyway && !isset($w->bracedAnyway[$id])) {
                $w->bracedAnyway[$id] = true;
                $w->shared->held[] = $node;
            }
            $forms[$path] = $anyway || ($w->forms[$id] ?? 0) > 0;
            $open[$node->type] = true;
        }
        foreach ($node->slotLists() as $name => $list) {
            foreach ($list as $at => $child) {
                $own = $child->path === "{$node->path}/{$name}" ? "{$path}/{$name}" : "{$path}/{$name}/{$at}";
                self::markReadonlyForms($w, $child, $own, $open, $forms);
            }
        }
    }

    /**
     * Gives each emphasis and strong node below `node` its form (carve-js `bracedPair`): braced for its content or
     * place, which `bracedAnyway` records, or where a round asked for it (`forms`), and bare otherwise.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param array<DecodedValue> $array `node` as its array, changed in place.
     * @param array<string, true> $open The kinds of the emphasis and strong nodes around `node`.
     * @param bool $note
     */
    public static function markForms(WriterState $w, Node $node, array &$array, array $open, bool $note = false): void
    {
        if ($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong) {
            $id = spl_object_id($node);
            $anyway = PairForm::bracedAnyway($node, isset($open[$node->type]));
            if ($anyway && $note && !isset($w->bracedAnyway[$id])) {
                $w->bracedAnyway[$id] = true;
                $w->shared->held[] = $node;
            }
            $array[Inline::BRACED_FORM] = $anyway || ($w->forms[$id] ?? 0) > 0;
            $open[$node->type] = true;
        }
        foreach ($node->slotLists() as $name => $list) {
            if (!is_array($array[$name] ?? null)) {
                continue;
            }
            foreach ($list as $at => $child) {
                if ($child->path === "{$node->path}/{$name}") {
                    self::markForms($w, $child, $array[$name], $open, $note);
                } elseif (is_array($array[$name][$at] ?? null)) {
                    self::markForms($w, $child, $array[$name][$at], $open, $note);
                }
            }
        }
    }
}

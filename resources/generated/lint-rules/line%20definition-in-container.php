<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['363820d98681036b'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:>[ \\t]+)*(?<label>\\[.+?\\]:|\\{\\$[A-Za-z0-9_][A-Za-z0-9_-]*(?:[ \\t][^{}\\n]*)?\\}(?:\\{[^{}\\n]*\\})*:).', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['6ef9536b81c3aae6'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<label>\\[.+?\\]:|\\{\\$[A-Za-z0-9_][A-Za-z0-9_-]*(?:[ \\t][^{}\\n]*)?\\}(?:\\{[^{}\\n]*\\})*:).', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['168de91302c9e4bd'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['ad60fbe565ab7bf7'] = function (stdClass $record) : mixed {
        $list = $this->field('ancestors', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if (in_array($copy->item ?? null, self::set(array (
  0 => 'admonition',
  1 => 'block_quote',
  2 => 'definition_description',
  3 => 'definition_list',
  4 => 'directive',
  5 => 'div',
  6 => 'figure_group',
  7 => 'list',
  8 => 'list_item',
)), true)) {
                return true;
            }
        }

        return false;
    };
    $functions['dfb5b77ba135270a'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'definition_term',
  1 => 'line',
  2 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy((self::truthy($this->generatedRuleCache['line definition-in-container']['363820d98681036b']($record)) && self::truthy((self::truthy((self::truthy($this->field('lazy', $record)) && self::truthy(self::containsValue($this->field('ancestors', $record), 'block_quote')))) || self::truthy($this->generatedRuleCache['line definition-in-container']['6ef9536b81c3aae6']($record)))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::containsValue($this->field('ancestors', $record), 'footnote')))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy((($record->leaf ?? null) === ('definition_term'))) && self::truthy((!self::truthy($record->leaf_first ?? null))) && self::truthy((!self::truthy($this->generatedRuleCache['line definition-in-container']['168de91302c9e4bd']($record)))))))) === false) {
            return false;
        }
        if (self::truthy((self::truthy($this->generatedRuleCache['line definition-in-container']['168de91302c9e4bd']($record)) || self::truthy($this->generatedRuleCache['line definition-in-container']['ad60fbe565ab7bf7']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};
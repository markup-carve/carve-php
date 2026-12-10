<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['1c342da1a232fafd'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]*(?<m>(?:(?://|--|/\\*|<!--)[ \\t]*)?#(?:end)?region(?:[^A-Za-z0-9_]|$))', 'i');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['97919864dbf5ce9f'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line region-marker-renders-as-text']['1c342da1a232fafd']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};
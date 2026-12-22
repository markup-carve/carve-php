<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['49d1aa5e00383abc'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:[^<]++|(?:<<)*(?:<<(?:[^<]|$)|<(?:[^!<]|$|!(?:[^-]|$)|!-(?:[^-]|$)|!--(?:[^-\\n\\r\\u{2028}\\u{2029}]|-[^-\\n\\r\\u{2028}\\u{2029}]|--+[^->\\n\\r\\u{2028}\\u{2029}])*--+>)))*?<*(?<tag></?[A-Za-z][A-Za-z0-9_:-]*(?:[ \\t][^<>]*)?/?>)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['ae104ee9c333269d'] = function (stdClass $record) : mixed {
        if (self::truthy((self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'heading',
  1 => 'paragraph',
)), true)) || self::truthy(in_array($record->leaf ?? null, self::set('row_leaves'), true)))) === false) {
            return false;
        }
        if (self::truthy(self::containsValue($this->field('text', $record), '<')) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line bare-html-tag']['49d1aa5e00383abc']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};
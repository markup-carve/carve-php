<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['9b43e4711b1033c5'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|\\n)[ \\t]*(?:carve|carve-version):[ \\t]*(?<v>\\S*[^\\d.\\s]\\S*|\\.\\S*|\\S*\\.|\\S*\\.\\.\\S*|0*[1-9]\\d*(?:\\.\\d+)*|0+\\.0*(?:[3-9]|[1-9]\\d+)(?:\\.\\d+)*|0+\\.0*2(?:\\.0+)*\\.0*[1-9]\\d*(?:\\.\\d+)*)[ \\t]*(?:\\n|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['68fbfc4b889c3e90'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->simpleRelatedField($record, 'parent', 'type')) === ('document'))) === false) {
            return false;
        }
        if (self::truthy((($this->simpleRelatedField($record, 'line', 'number')) === (1))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block carve-version-unsupported']['9b43e4711b1033c5']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['400a34df02077b4d'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|\\n)[ \\t]*(?:carve|carve-version):[ \\t]*(?<v>0*[1-9]\\d*(?:\\.\\d+)*|0+\\.0*(?:[3-9]|[1-9]\\d+)(?:\\.\\d+)*|0+\\.0*2(?:\\.0+)*\\.0*[1-9]\\d*(?:\\.\\d+)*)[ \\t]*(?:\\n|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['9fd0e6bd9aa40b0b'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block carve-version-unsupported']['400a34df02077b4d']($record)) ? $this->groups['v'][0] ?? null : -1;
    };

    return $functions;
};
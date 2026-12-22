<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['717ec81320d37067'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|\\n)[ \\t]*(?:carve|carve-version):[ \\t]*(?:(?<v>0*[1-9][0-9]*(?:\\.[0-9]+)*|0+\\.0*(?:[3-9]|[1-9][0-9]+)(?:\\.[0-9]+)*|0+\\.0*2(?:\\.0+)*\\.0*[1-9][0-9]*(?:\\.[0-9]+)*|(?:[0-9.]*[^0-9. \\t\\r\\n]|[0-9.]*\\r+[^ \\t\\r\\n]|(?:[0-9]+\\.)*\\.)[^ \\t\\n]*?|[0-9.]*\\.)[ \\t]*(?:\\r?\\n|$)|(?<cr>[0-9.]*\\r+?)(?:[ \\t]+(?:\\r?\\n|$)|\\r\\n|(?<eof>$)))', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['9e54779381b07060'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->simpleRelatedField($record, 'parent', 'type')) === ('document'))) === false) {
            return false;
        }
        if (self::truthy((($this->simpleRelatedField($record, 'line', 'number')) === (1))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block carve-version-unsupported']['717ec81320d37067']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('lt', $this->groups['eof'][0] ?? null, $record->end ?? null)))) === false) {
            return false;
        }
        return true;
    };
    $functions['6e9dd00188884587'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|\\n)[ \\t]*(?:carve|carve-version):[ \\t]*(?<v>0*[1-9][0-9]*(?:\\.[0-9]+)*|0+\\.0*(?:[3-9]|[1-9][0-9]+)(?:\\.[0-9]+)*|0+\\.0*2(?:\\.0+)*\\.0*[1-9][0-9]*(?:\\.[0-9]+)*)[ \\t]*(?:\\r?\\n|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['48c1b3a7c4af8140'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block carve-version-unsupported']['6e9dd00188884587']($record)) ? $this->groups['v'][0] ?? null : -1;
    };

    return $functions;
};
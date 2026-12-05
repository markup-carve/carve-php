<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e0966921a1b2f93c'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $this->field('line.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[^`]*(?<run>`{3,})', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'line.text',
), $record));
        return true;
    };
    $functions['e532054d9f7fd570'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy($functions['e0966921a1b2f93c']($record)) ? self::sliceValue($this->field('line.text', $record), (self::integer($this->groups['run'][0] ?? null) - self::integer($this->simpleRelatedField($record, 'line', 'start'))), (self::integer($this->groups['run'][1] ?? null) - self::integer($this->simpleRelatedField($record, 'line', 'start'))), true) : '';
    };
    $functions['bd07d51d56e2f6fb'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy($functions['e0966921a1b2f93c']($record)) ? (self::integer($this->groups['run'][0] ?? null) - self::integer($this->simpleRelatedField($record, 'line', 'start'))) : -1;
    };
    $functions['29b3fd2f41e7205f'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['close'][0] ?? null;
    };
    $functions['90790f816996d768'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'last_line', 'end');
    };
    $functions['ddd4d095e5e623ad'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'line', 'number');
    };

    return $functions;
};
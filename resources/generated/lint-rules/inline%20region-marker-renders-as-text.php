<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['b5c7df2722763cff'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('node.value', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^#(?:end)?region(?:[^A-Za-z0-9_]|$)', 'i');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'node.value',
), $record));
        return true;
    };
    $functions['f09f60cd9c0f3b89'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('node.value', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^#(?:end)?region(?:[^A-Za-z0-9_]|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'node.value',
), $record));
        return true;
    };
    $functions['c81144959de7c500'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->field('node.form', $record)) === ('line'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['inline region-marker-renders-as-text']['b5c7df2722763cff']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline region-marker-renders-as-text']['f09f60cd9c0f3b89']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};
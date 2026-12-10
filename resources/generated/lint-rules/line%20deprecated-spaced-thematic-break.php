<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['537219b390a9d45d'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[-*_]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['ddc9644fc7ccf614'] = function (stdClass $record) : mixed {
        $from = self::integer($this->variable('run_start', $record));
        $line = $record->line->text ?? $record->text ?? '';
        $start = $record->line->start ?? $record->start ?? 0;
        return rtrim(substr($line, $from - $start), " \t");
    };
    $functions['710e683098b621eb'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->generatedRuleCache['line deprecated-spaced-thematic-break']['ddc9644fc7ccf614']($record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\*(?:[ 	]*\\*){2,}$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'text_from' => 
  array (
    'v' => 'run_start',
  ),
), $record));
        return true;
    };
    $functions['bfa53db1c7953885'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->generatedRuleCache['line deprecated-spaced-thematic-break']['ddc9644fc7ccf614']($record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^-(?:[ 	]*-){2,}$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'text_from' => 
  array (
    'v' => 'run_start',
  ),
), $record));
        return true;
    };
    $functions['4b5dce86930e1e8c'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->generatedRuleCache['line deprecated-spaced-thematic-break']['ddc9644fc7ccf614']($record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^_(?:[ 	]*_){2,}$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'text_from' => 
  array (
    'v' => 'run_start',
  ),
), $record));
        return true;
    };
    $functions['3acbb5691a51614c'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->generatedRuleCache['line deprecated-spaced-thematic-break']['ddc9644fc7ccf614']($record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('[ 	]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'text_from' => 
  array (
    'v' => 'run_start',
  ),
), $record));
        return true;
    };
    $functions['909a21722e8da748'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['line deprecated-spaced-thematic-break']['537219b390a9d45d']($record)) === false) {
            return false;
        }
        if (self::truthy((self::truthy($this->generatedRuleCache['line deprecated-spaced-thematic-break']['710e683098b621eb']($record)) || self::truthy($this->generatedRuleCache['line deprecated-spaced-thematic-break']['bfa53db1c7953885']($record)) || self::truthy($this->generatedRuleCache['line deprecated-spaced-thematic-break']['4b5dce86930e1e8c']($record)))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line deprecated-spaced-thematic-break']['3acbb5691a51614c']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['6035f40bedb0ee92'] = function (stdClass $record) : mixed {
        return self::string(' 	') . self::string(self::sliceValue($record->body ?? null, 0, 1, true));
    };
    $functions['ca16a4981b9e7521'] = function (stdClass $record) : mixed {
        $a = $record->body_start ?? null;
        $b = $this->generatedRuleCache['line deprecated-spaced-thematic-break']['6035f40bedb0ee92']($record);
        return $this->binaryValue('extend_left', $a, $b, array (
  0 => 
  array (
    'f' => 'body_start',
  ),
  1 => 
  array (
    'concat' => 
    array (
      0 => ' 	',
      1 => 
      array (
        'slice' => 
        array (
          0 => 
          array (
            'f' => 'body',
          ),
          1 => 0,
          2 => 1,
        ),
      ),
    ),
  ),
), $record);
    };
    $functions['cfb4b878edd55fdd'] = function (stdClass $record) : mixed {
        $a = $this->generatedRuleCache['line deprecated-spaced-thematic-break']['ca16a4981b9e7521']($record);
        $b = ' 	';
        return $this->binaryValue('skip_right', $a, $b, array (
  0 => 
  array (
    'extend_left' => 
    array (
      0 => 
      array (
        'f' => 'body_start',
      ),
      1 => 
      array (
        'concat' => 
        array (
          0 => ' 	',
          1 => 
          array (
            'slice' => 
            array (
              0 => 
              array (
                'f' => 'body',
              ),
              1 => 0,
              2 => 1,
            ),
          ),
        ),
      ),
    ),
  ),
  1 => ' 	',
), $record);
    };

    return $functions;
};
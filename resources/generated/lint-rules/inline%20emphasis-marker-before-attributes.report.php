<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['f47f84805dad6fe6'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('text', $record);
    };
    $functions['45340cb9487a3891'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['blk'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['blk'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };
    $functions['eaeeb71c28c08540'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreAttributeLine(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'blk',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'blk',
          'at' => 'end',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
  ),
), $record, 'attribute_line');
    };
    $functions['5e414cc0ee411be5'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->type ?? null) === ('text_run'))) === false) {
            return false;
        }
        if (self::truthy($functions['eaeeb71c28c08540']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['3f2652492c0ffbd3'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['m'][0] ?? null;
    };
    $functions['65ce3883a3f2fd82'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['blk'][1] ?? null;
    };
    $functions['3e71c45973420cbe'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['m'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['m'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };
    $functions['1bbb8da276e52655'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->type ?? null) !== ('text_run'))) === false) {
            return false;
        }
        if (self::truthy((($this->groups['run'][1] ?? null) === ($record->end ?? null))) === false) {
            return false;
        }
        if (self::truthy(((self::sliceValue($this->field('text', $record), (self::integer($this->groups['m'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['m'][1] ?? null) - self::integer($record->start ?? null)), true)) === ((self::truthy((($record->type ?? null) === ('strong'))) ? '*' : '/')))) === false) {
            return false;
        }
        if (self::truthy($this->field('node.attrs', $record) !== null) === false) {
            return false;
        }
        return true;
    };
    $functions['73c81129aa13cd4b'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['m'][1] ?? null;
    };
    $functions['5d20142d38f90ebe'] = function (stdClass $record) use (&$functions): mixed {
        return $record->type ?? null;
    };
    $functions['b5583af6da681595'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('node.pos.startLine', $record);
    };
    $functions['7ad1f03d047d2dbb'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('node.pos.startColumn', $record);
    };

    return $functions;
};
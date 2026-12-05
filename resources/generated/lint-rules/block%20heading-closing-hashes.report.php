<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['dd0ff99718657094'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['run'][0] ?? null;
    };
    $functions['c402fbe5c4f436cb'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['run'][1] ?? null;
    };
    $functions['5a91b107f32e1e7e'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('last_line.text', $record);
        $b = (self::integer($this->groups['run'][0] ?? null) - self::integer($this->simpleRelatedField($record, 'last_line', 'start')));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['run'][1] ?? null) - self::integer($this->simpleRelatedField($record, 'last_line', 'start'))))) : "";
    };
    $functions['bfa1e221254466de'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreRun(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'last_line.text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'run',
        ),
        1 => 
        array (
          'f' => 'last_line.start',
        ),
      ),
    ),
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'run',
          'at' => 'end',
        ),
        1 => 
        array (
          'f' => 'last_line.start',
        ),
      ),
    ),
  ),
), $record, 'run');
    };

    return $functions;
};
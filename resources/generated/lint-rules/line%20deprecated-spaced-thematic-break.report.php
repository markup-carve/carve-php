<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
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
    $functions['1670bf1db55fe2b5'] = function (stdClass $record) : mixed {
        return $this->variable('run_start', $record);
    };
    $functions['1bb43a8acc2c8790'] = function (stdClass $record) : mixed {
        return $record->body_end ?? null;
    };

    return $functions;
};
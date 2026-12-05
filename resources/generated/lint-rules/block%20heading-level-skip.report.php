<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['2eb8558da413240a'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'heading',
  ),
  'before' => true,
  'field' => 'node.level',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };
    $functions['bd5554d33e96f8c0'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('previous', $record);
    };
    $functions['96561731c7362190'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('node.level', $record);
    };

    return $functions;
};
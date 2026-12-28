<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: the attributes of a first term are read as those of its list, whose own ones do not read back then.
 */
final class DefinitionListAttrs7801Test extends TestCase
{
    /**
     * @param string $list
     * @param string $term
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('lists')]
    public function testReportsTheListAndTheTerm(string $list, string $term, string $source, array $losses): void
    {
        $tree = Carve::decodeTree(<<<JSON
            {"type":"document","astVersion":"3.0","children":[{"type":"definition_list"$list,"children":[
              {"type":"definition_term"$term,"children":[{"type":"text","value":"t"}]},
              {"type":"definition_description","children":[{"type":"paragraph","children":[{"type":"text","value":"x"}]}]}]}]}
            JSON);
        $written = Carve::writeWithDiagnostics($tree);
        $found = array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics);

        self::assertSame(
            [$source . ":: t\n: x\n", array_map(static fn (string $path): string => 'field-unspellable /children/0' . $path, $losses)],
            [$written->source, $found],
        );
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function lists(): iterable
    {
        $id = ',"attrs":{"id":"i33"}';
        $class = ',"attrs":{"classes":["c"]}';
        $style = ',"attrs":{"keyValues":[["style","break-before:page"]]}';

        yield 'id and style' => [$id, $style, "{#i33}\n{style=break-before:page}\n", ['/attrs', '/children/0/attrs']];
        yield 'only the term' => ['', $style, "{style=break-before:page}\n", ['/children/0/attrs']];
        yield 'the same id' => [$id, $id, "{#i33}\n{#i33}\n", ['/children/0/attrs']];
        yield 'the same class' => [$class, $class, "{.c}\n{.c}\n", ['/attrs', '/children/0/attrs']];

        $key = static fn (string $name): string => ',"attrs":{"keyValues":[["' . $name . '","x"]]}';

        yield 'the same key in another case' => [$key('K'), $key('k'), "{K=x}\n{k=x}\n", ['/children/0/attrs']];
        yield 'two languages' => [',"lang":"de"', ',"lang":"fr"', "{:de}\n{:fr}\n", ['/lang', '/children/0/lang']];
    }
}

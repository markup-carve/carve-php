<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-027: a top-level Djot heading with an authored id keeps only the id. Expected values are those of carve-js.
 */
final class DjotHeadingSection7542Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function headings(): iterable
    {
        $dropped = static fn (string $name): string => 'Attribute ' . $name . ' of a section dropped';
        $handler = 'Attribute onclick dropped: an event handler';

        yield 'id and class' => ["{#intro .lead}\n# T\n", "{#intro}\n= T\n", [$dropped('class')]];
        yield 'class and id' => ["{.lead #intro}\n# T\n", "{#intro}\n= T\n", [$dropped('class')]];
        yield 'several classes' => ["{#intro .a .b}\n# T\n", "{#intro}\n= T\n", [$dropped('class')]];
        yield 'two attribute lines' => ["{#i .a}\n{k=v}\n# T\n", "{#i}\n= T\n", [$dropped('class'), $dropped('k')]];
        yield 'title and language' => ["{#i title=t lang=de}\n# T\n", "{#i}\n= T\n", [$dropped('title'), $dropped('lang')]];
        yield 'an event handler' => ["{#i .a onclick=x}\n# T\n", "{#i}\n= T\n", [$handler, $dropped('class')]];
        yield 'an id that is falsy in PHP' => ["{#0 .a}\n# T\n", "{#0}\n= T\n", [$dropped('class')]];
        yield 'a deeper heading' => ["# A\n\n{#i .a}\n## *T*\n\np\n", "= A\n\n{#i}\n== *T*\n\np\n", [$dropped('class')]];
        yield 'two headings' => [
            "{#i .a}\n# A\n\n{#j .b}\n# B\n",
            "{#i}\n= A\n\n{#j}\n= B\n",
            [$dropped('class'), $dropped('class')],
        ];

        yield 'only an id' => ["{#intro}\n# T\n", "{#intro}\n= T\n", []];
        yield 'only a class' => ["{.lead}\n# T\n", "{.lead}\n= T\n", []];
        yield 'an empty id' => ["{id=\"\" .lead}\n# T\n", "{.lead}\n= T\n", []];
        yield 'an id in upper case' => ["{ID=i .a}\n# T\n", "{#i .a}\n= T\n", []];
        yield 'an id emptied in upper case' => ["{#i ID=\"\" .a}\n# T\n", "{#i}\n= T\n", [$dropped('class')]];
        yield 'in a quote' => ["> {#i .a}\n> # T\n", "> {#i .a}\n> = T\n", []];
        yield 'in a div' => ["::: x\n{#i .a}\n# T\n:::\n", "::: x\n{#i .a}\n= T\n:::\n", []];
        yield 'in an item' => ["- {#i .a}\n  # T\n", "- {#i .a}\n  = T\n", []];
        yield 'in a footnote' => ["[^1]\n\n[^1]: {#i .a}\n     # T\n", "[^1]\n\n[^1]: {#i .a}\n  = T\n", []];
    }

    /**
     * @param string $input
     * @param string $expected
     * @param array<string> $messages
     */
    #[DataProvider('headings')]
    public function testHeadingAttributes(string $input, string $expected, array $messages): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame($messages, array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->message, $result->diagnostics));
        self::assertSame(
            array_fill(0, count($messages), 'import-attribute-dropped'),
            array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->code->value, $result->diagnostics),
        );
    }

    public function testReportsTheEventHandlerOfAnyElement(): void
    {
        $result = Carve::importDocument("{.a onclick=x}\np\n", ...Opts::import(['from' => 'djot']));

        self::assertSame("{.a}\np\n", $result->source);
        self::assertSame('Attribute onclick dropped: an event handler', $result->diagnostics[0]->message);
    }
}

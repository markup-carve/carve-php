<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\Hub\DjotBlockParser;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotEscapedDestinationSpaces6628Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function destinations(): array
    {
        return [
            'link' => ['[t](/u\\ b\\ c)', "[t](/u%20b%20c)\n"],
            'image' => ['![t](/u\\ b\\ c)', "![t](/u%20b%20c)\n"],
            'nested destination' => ['[t](/u\\(x\\ y))', "[t](/u\\(x%20y))\n"],
            'escaped backslash stays' => ['[t](/u\\\\ b)', "[t](/u\\%20b)\n"],
            'mixed escapes' => ['[t](/u\\\\ b\\ c)', "[t](/u\\%20b%20c)\n"],
            'space after a destination line break' => ["[t](/u\n\\ b)", "[t](/u%20b)\n"],
            'escaped parenthesis stays' => ['[t](/u\\(x)', "[t](/u\\(x)\n"],
        ];
    }

    #[DataProvider('destinations')]
    public function testDestination(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testReferenceDefinitionKeepsItsDjotReading(): void
    {
        $input = "[t][r]\n\n[r]: /u\\ b\n";

        self::assertSame("[t][r]\n\n\\[r]: \\/u\u{A0}b\n", Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testAnchorWarningUsesCorrectedDestination(): void
    {
        $parser = (new DjotBlockParser())->setCollectWarnings(true);
        $parser->parse("[t](#u\\ b)\n\nX{id=\"u b\"}\n");

        self::assertSame([], $parser->getWarnings());
    }
}

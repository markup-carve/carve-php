<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-125 row one (carve-php#7795): a brace that an earlier round of the kind rescue escaped reads on into
 * nothing, so it does not take the repair of a node behind another one.
 */
final class KindRescueStaleBrace7795Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function inputs(): iterable
    {
        yield 'the ticket' => [
            "|=<a|\nSee </#fig-x-a>.\n{=x <b>*}</b>. <s>~}</s> \n|= A |= B |\n|={>^} A |\n\n> ![a](a.png)",
            "\\|=[.\n\\{=x {*\\*}*}. {~\\~}~}\n\\|= A |= B |\n\\|=\\{>^} A |\n\\> !\\[a\\](a.png)]{see}\n",
        ];

        yield 'a brace among closers' => [
            '<p>' . str_repeat('<b>*}</b> ', 6) . '{=x ' . str_repeat('<b>*}</b> ', 23) . '</p>',
            str_repeat('{*\*}*} ', 6) . '\{=x ' . rtrim(str_repeat('{*\*}*} ', 23)) . "\n",
        ];
    }

    #[DataProvider('inputs')]
    public function testEveryNodeKeepsItsText(string $html, string $source): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        WrittenAs::assert($source, $result->source);
        $codes = array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics);
        self::assertSame([], array_values(array_filter($codes, static fn (string $code): bool => str_ends_with($code, '-unspellable'))));
    }
}

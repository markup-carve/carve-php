<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7558: the source record of a claimed div holds its title as it is spelled (C2-X-026).
 */
final class ClaimedDivTitle7558Test extends TestCase
{
    /**
     * @var array
     */
    private const OPTIONS = ['extensions' => ['carve.details', 'carve.spoiler', 'carve.spoilerBlock', 'carve.tabs', 'carve.term']];

    /**
     * @var string
     */
    private const DEFINITIONS = "*[API]: exp\n\n[r]: https://x.org\n\n";

    /**
     * @var array
     */
    private const TITLES = [
        'More', 'The *big* one', 'a `code` b', '[x](https://a.b "t")', '[API][r]', '[r]', '\\[r\\]', 'The API', "It's a -- b ...",
        'a \\"q\\" b', 'a \\*b\\*', 'H{~2~}O', '$`x^2`', ':spoiler[y *z*]', ':term[API]', '![i](a.png)', '[x]{.c}', '/a *b*/',
        'tail \\\\', 'é 日本: x?', '',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function forms(): array
    {
        return [
            'details' => ["::: details \"%s\"\nx\n:::\n"],
            'details with a label and attributes' => ["{#i .c}\n::: details \"%s\" [lab]\nx\n:::\n"],
            'an empty details' => ["::: details \"%s\"\n:::\n"],
            'a nested spoiler' => [":::: details \"%s\"\n::: spoiler \"%s\"\nx\n:::\n::::\n"],
            'a quote' => ["> ::: details \"%s\"\n> x\n> :::\n"],
            'a div around it' => [":::: wrap\n::: details \"%s\"\nx\n:::\n::::\n"],
            'a body with an abbreviation' => ["::: details \"%s\"\nx API\n:::\n"],
        ];
    }

    #[DataProvider('forms')]
    public function testKeepsTheTitleWithAndWithoutTheExtension(string $form): void
    {
        foreach (self::TITLES as $title) {
            $text = Carve::format(self::DEFINITIONS . str_replace('%s', $title, $form));
            $this->assertSame($text, Carve::format($text, Opts::of(self::OPTIONS)));
            $written = Carve::writeWithDiagnostics(Carve::parse($text, Opts::of(self::OPTIONS)));
            $this->assertSame([$text, []], [$written->source, $written->diagnostics]);
        }
    }

    public function testRecordsTheSpellingOfADivTitleAndTheTextOfAFenceTitle(): void
    {
        $this->assertSame('The *big* \\"one\\"', self::node("::: details \"The *big* \\\"one\\\"\"\nx\n:::\n")['source']['title']);
        $fence = self::node("```mermaid \"a *b* \\\"c\\\"\"\nx\n```\n", ['extensions' => FencedRender::mermaid()->definitions()]);
        $this->assertSame('a *b* "c"', $fence['source']['title']);
    }

    /**
     * C2-X-023
     */
    public function testWritesTheFallbackWhereTheRecordedTitleIsNotCanonical(): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse("::: details \"T\"\nx\n:::\n", Opts::of(self::OPTIONS))), true);
        foreach (['a "b"', 'a "b" [c]', 'a" [b] "', "a\nb", '{*b*}', ' x ', 'a" [b', 'a\\\\" [b', 'a\\'] as $title) {
            $tree['children'][0]['source']['title'] = $title;
            foreach ([[], self::OPTIONS] as $options) {
                $written = Carve::writeWithDiagnostics(Opts::doc($tree), Opts::of($options));
                $this->assertSame("*T*\n\nx\n", $written->source, $title);
                $this->assertSame(['structure-unspellable'], array_map(static fn ($d): string => $d->code->value, $written->diagnostics));
            }
        }
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function node(string $source, array $options = self::OPTIONS): array
    {
        return json_decode(Carve::encodeTree(Carve::parse($source, Opts::of($options))), true)['children'][0];
    }
}

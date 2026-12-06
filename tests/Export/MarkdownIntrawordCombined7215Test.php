<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use League\CommonMark\CommonMarkConverter;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownIntrawordCombined7215Test extends TestCase
{
    public function testRestoresTheRepresentableExportSpelling(): void
    {
        $source = 'a{/*y*/}b';
        $markdown = Carve::writeTo('markdown', Carve::parse($source));

        self::assertSame("a***y***b\n", $markdown);
        self::assertSame(Carve::render($source), trim((string)(new CommonMarkConverter())->convert($markdown)));
        self::assertSame(
            Carve::render($source),
            Carve::render(Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source),
        );
    }

    public function testNeighboringTextAndContentVariantsReadBack(): void
    {
        $before = ['a', 'word', '3', 'é', 'x_', 'x.', 'x!', 'x ', '(', 'q/r'];
        $after = ['b', 'word', '4', 'é', '_x', '.x', '!x', ' x', ')', 'r/q'];
        $content = ['y', 'long', '42', 'é', 'a b', 'x!', '(q)', 'q?r', 'x_2', 'one two'];
        $converter = new CommonMarkConverter();
        $checked = 0;
        foreach ($before as $left) {
            foreach ($after as $right) {
                foreach ($content as $inner) {
                    $source = $left . '{/*' . $inner . '*/}' . $right;
                    $expected = Carve::render($source);
                    $markdown = Carve::writeTo('markdown', Carve::parse($source));
                    self::assertSame($expected, trim((string)$converter->convert($markdown)), $source);
                    self::assertSame(
                        $expected,
                        Carve::render(Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->source),
                        $source,
                    );
                    $checked++;
                }
            }
        }
        self::assertSame(1000, $checked);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function familyCases(): array
    {
        return [
            'heading' => ['# a{/*y*/}b'],
            'quote' => ['> a{/*y*/}b'],
            'list' => ['- a{/*y*/}b'],
            'siblings' => ['a{/*y*/}b and c{/*z*/}d'],
            'adjacent emphasis' => ['a{/*y*/}b{/q/}'],
            'nested emphasis' => ['{/outer {/*y*/}b/}'],
            'separate strong children' => ['a{/{*x*}y{*z*}/}b'],
            'strong with text' => ['a{/{*x*}y/}b'],
            'emphasis inside strong' => ['a{*x{/y/}*}b'],
            'adjacent strong children' => ['a{/{*x*}{*z*}/}b'],
        ];
    }

    #[DataProvider('familyCases')]
    public function testNestingContainersAndSiblingsKeepTheirMarkTree(string $source): void
    {
        $markdown = Carve::writeTo('markdown', Carve::parse($source));
        $actual = (string)(new CommonMarkConverter())->convert($markdown);
        preg_match_all('#</?(?:em|strong)>#', $actual, $actualMarks);
        preg_match_all('#</?(?:em|strong)>#', Carve::render($source), $expectedMarks);

        self::assertSame($expectedMarks[0], $actualMarks[0], $source);
    }
}

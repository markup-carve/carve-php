<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text behind a shortcut reference (carve#7534, carve-js#6143).
 */
final class ShortcutTail7534Test extends TestCase
{
    /**
     * @var string
     */
    private const DEFINITION = "\n\n[guide]: /guide\n";

    #[DataProvider('kept')]
    public function testKeepsTheBackslash(string $line): void
    {
        $source = $line . self::DEFINITION;

        $this->assertSame($source, Carve::format($source));
        $this->assertSame($source, Carve::write(Carve::parse($source)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function kept(): array
    {
        $lines = [
            'See the [guide]\\(new in 2.0) first.', '[guide]\\(a)', '[guide]\\(a', '[guide]\\(tm)', '![guide]\\(a b) x',
            '*[guide]\\(a)*', '[guide]\\(a) and [guide]\\(b)', '[guide]\\("q")', '[guide]\\[]', '[guide]\\[a]',
            '![guide]\\[a]', '| [guide]\\(a) | b |', '| [guide]\\("q") | b |', '| [guide]\\(a "t") | b |',
            '| [guide]\\[] | b |', '| [guide]\\[a] | b |', '| b | ![guide]\\[a] |', '^[[guide]\\("q")]',
            '[a [guide]\\("q")]{.k}',
        ];

        return array_combine($lines, array_map(static fn (string $line): array => [$line], $lines));
    }

    #[DataProvider('respelled')]
    public function testWritesTheCanonicalForm(string $line, string $canonical): void
    {
        $source = $line . self::DEFINITION;
        $written = Carve::format($source);

        $this->assertSame($canonical . self::DEFINITION, $written);
        $this->assertSame(Carve::render($source), Carve::render($written));
        $this->assertSame($written, Carve::format($written));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function respelled(): array
    {
        return [
            'collapsed' => ['[guide][]\\(a)', '[guide][](a)'],
            'full' => ['[guide][guide]\\(a)', '[guide][guide](a)'],
            'space' => ['[guide] \\(a)', '[guide] (a)'],
            'second bracket' => ['[guide]\\[a]\\[b]', '[guide]\\[a][b]'],
            'no abbreviation' => ['*[guide]\\: x* y', '{*[guide]: x*} y'],
        ];
    }
}

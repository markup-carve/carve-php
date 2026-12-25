<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#6557, carve-php#6558: a key is read by its spelling, whatever PHP makes of it as an array key.
final class DjotAttributeKeys6557Test extends TestCase
{
    /**
     * @var string
     */
    private const NO_KEY = ' dropped: a name that is no key';

    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function provider(): iterable
    {
        yield 'link' => ["[t](/u){0=v}\n", "[t](/u)\n", ['Attribute 0' . self::NO_KEY]];
        yield 'block, first key' => ["{5=v a=b}\np\n", "{a=b}\np\n", ['Attribute 5' . self::NO_KEY]];
        yield 'block, later key' => ["{a=b 5=v}\np\n", "{a=b}\np\n", ['Attribute 5' . self::NO_KEY]];
        yield 'classes of two groups' => [
            "{6=w .a}\n{7=u .b}\np\n",
            "{.a .b}\np\n",
            ['Attribute 6' . self::NO_KEY, 'Attribute 7' . self::NO_KEY],
        ];

        yield 'block over two lines' => ["{5=v\n 6=w}\np\n", "p\n", ['Attribute 5' . self::NO_KEY, 'Attribute 6' . self::NO_KEY]];
        yield 'word' => ["x{5=v k=w}{.c} y\n", "[x]{.c k=w} y\n", ['Attribute 5' . self::NO_KEY]];
        yield 'image and reference' => [
            "![t][r]{7=w}\n\n{5=v}\n[r]: /u\n",
            "![t](/u)\n",
            ['Attribute 5' . self::NO_KEY, 'Attribute 7' . self::NO_KEY],
        ];

        yield 'table row' => ["| a |{5=v}\n", "\\| a [|]{}\n", ['Attribute 5' . self::NO_KEY]];
        yield 'item of an input with NUL' => ["a\0\n\n- x\n  {5=v}\n", "a\u{FFFD}\n\n- x\n", ['Djot trailing soft break removed']];
        yield 'underscore, block' => ["{_x=v}\np\n", "{_x=v}\np\n", []];
        yield 'underscore, code' => ["{_x=v}\n```\nx\n```\n", "{_x=v}\n```\nx\n```\n", []];
        yield 'underscore, inline' => ["[t](/u){_x=v}\n", "[t](/u)\\{_x=v}\n", []];
        yield 'colon' => ["{:x=v}\np\n", "p\n", ['Attribute :x' . self::NO_KEY]];
        yield 'line below a term' => [
            ": t\n{k=v}\np\n",
            ":: t\n: %%\n\n{k=v}\np\n",
            [],
        ];
    }

    /**
     * @param string $djot
     * @param string $carve
     * @param array<string> $messages
     */
    #[DataProvider('provider')]
    public function testKey(string $djot, string $carve, array $messages): void
    {
        $result = Carve::importDocument($djot, ...Opts::import(['from' => 'djot']));

        $this->assertSame($carve, $result->source);
        $this->assertSame($messages, array_map(static fn ($diagnostic): string => $diagnostic->message, $result->diagnostics));
    }
}

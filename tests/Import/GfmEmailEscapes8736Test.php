<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * GFM 6.9: an escape belongs to an address, as cmark-gfm reads it (carve#8736).
 */
final class GfmEmailEscapes8736Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function inputs(): array
    {
        return [
            'a dot' => [
                "a@b.c\\.d\n",
                "[a@b.c.d](mailto:a@b.c.d)\n",
            ],
            'a hyphen' => [
                "a@b.c\\-d x\n",
                "[a@b.c-d](mailto:a@b.c-d) x\n",
            ],
            'no escape' => [
                "a@b.c. x\n",
                "[a@b.c](mailto:a@b.c). x\n",
            ],
            'an xmpp address with a resource' => [
                "a xmpp:a@b.c/d b\n",
                "a [xmpp:a@b.c/d](xmpp:a@b.c/d) b\n",
            ],
            'an xmpp address in emphasis' => [
                "_xmpp:a@b.c_ xmpp:a@b.c_d\n",
                "/[xmpp:a@b.c](xmpp:a@b.c)/ [xmpp:a@b.c_d](xmpp:a@b.c_d)\n",
            ],
            'an escape in an xmpp address' => [
                "xmpp:a@b.c\\.d/r\n",
                "[xmpp:a@b.c.d/r](xmpp:a@b.c.d/r)\n",
            ],
            'an xmpp address that ends an emphasis' => [
                "_contact xmpp:a@b.c_ _xmpp:a@b.c/r_ xmpp:a@b.c@\n",
                "/contact [xmpp:a@b.c](xmpp:a@b.c)/ /[xmpp:a@b.c/r](xmpp:a@b.c/r)/ xmpp:a@b.c@\n",
            ],
            'a reference to a slash behind an xmpp address' => [
                "xmpp:a@b.c&#47;r xmpp:a@b.c&sol;r\n",
                "[xmpp:a@b.c](xmpp:a@b.c)/r [xmpp:a@b.c](xmpp:a@b.c)/r\n",
            ],
            'a URL beside it' => [
                "http://a.b a@b.c\\.d\n",
                "[http://a.b](http://a.b) [a@b.c.d](mailto:a@b.c.d)\n",
            ],
        ];
    }

    #[DataProvider('inputs')]
    public function testTheAddressIsReadWhole(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source);
    }
}

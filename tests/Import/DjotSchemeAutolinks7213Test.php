<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7213: a Djot email autolink with an explicit scheme keeps it, as the 0.1 importers did (carve#2836).
 */
final class DjotSchemeAutolinks7213Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function autolinks(): iterable
    {
        foreach (['mailto:x@y', 'http://u@x/y', 'https://u@x/y', 'tel:a@b', 'foo:a@b'] as $address) {
            $source = '<' . $address . '>';
            foreach (['%s', 'before %s after', '> %s', '- %s', '| %s |'] as $context) {
                $input = sprintf($context, $source);

                yield $input => [$input, $address];
            }
        }
    }

    #[DataProvider('autolinks')]
    public function testKeepsTheExplicitScheme(string $input, string $address): void
    {
        $source = Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;

        self::assertStringContainsString('<' . $address . '>', $source);
        self::assertStringContainsString('href="' . $address . '"', Carve::toHtml($source));
    }

    public function testABareAddressTakesMailto(): void
    {
        $source = Carve::importDocument('<x@y>', ...Opts::import(['from' => 'djot']))->source;

        self::assertSame("[x@y](mailto:x@y)\n", $source);
        self::assertSame('<p><a href="mailto:x@y">x@y</a></p>', trim(Carve::toHtml($source)));
    }

    public function testAnAddressNoCarveAutolinkSpellsKeepsItsSchemeAsALink(): void
    {
        $source = Carve::importDocument('<mailto:a^b@c>', ...Opts::import(['from' => 'djot']))->source;

        self::assertSame("[mailto:a^b@c](mailto:a^b@c)\n", $source);
        self::assertSame('<p><a href="mailto:a^b@c">mailto:a^b@c</a></p>', trim(Carve::toHtml($source)));
    }
}

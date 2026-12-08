<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OptionPointerTest extends TestCase
{
    /**
     * @return array<string, array{0: \Closure(): mixed, 1: string}>
     */
    public static function refusals(): array
    {
        return [
            'stage mismatch CC-506' => [
                static fn (): string => Carve::render(
                    'x',
                    ...Opts::render(['alignTables' => true]),
                ), '/alignTables',
            ],
            'unknown key with pointer escapes' => [
                static fn (): mixed => Carve::parse(
                    'x',
                    Opts::of(['bad/name~' => true]),
                ), '/bad~1name~0',
            ],
            'invalid value' => [static fn (): string => Carve::render('x', ...Opts::render(['profile' => 'not-a-profile'])), '/profile'],
            'invalid nested value' => [
                static fn (): string => Carve::render(
                    'x',
                    ...Opts::render(['urlPolicy' => ['unknown' => []]]),
                ), '/urlPolicy',
            ],
        ];
    }

    #[DataProvider('refusals')]
    public function testOptionRefusalNamesItsOption(Closure $call, string $path): void
    {
        try {
            $call();
            self::fail('Expected an option refusal');
        } catch (CarveOptionError $error) {
            self::assertSame($path, $error->path);
        }
    }
}

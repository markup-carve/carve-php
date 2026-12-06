<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class SmartQuotesProfileTest extends TestCase
{
    public function testLocaleQuotesFollowAllowedProfiles(): void
    {
        $source = "He said \"hi\" and 'bye'.\n";
        $extension = SmartQuotes::bundle('de');

        foreach (['full', 'article', 'comment', 'minimal'] as $profile) {
            self::assertSame(
                '<p>He said „hi“ and ‚bye‘.</p>',
                Carve::render($source, ...Opts::render(['profile' => $profile, 'extensions' => [$extension]])),
                $profile,
            );
        }
        self::assertSame(
            '<p>He said "hi" and \'bye\'.</p>',
            Carve::render($source, ...Opts::render(['profile' => 'article', 'extensions' => [$extension], 'smartTypography' => false])),
        );
    }

    public function testLocaleQuotesInDegradedNodes(): void
    {
        $extension = SmartQuotes::bundle('de');
        foreach (['comment', 'minimal'] as $profile) {
            self::assertSame(
                '<p>a <strong>‚b‘</strong> c</p>',
                Carve::render("a *'b'* c\n", ...Opts::render(['profile' => $profile, 'extensions' => [$extension]])),
                $profile,
            );
        }
    }

    public function testLocaleQuotesInNestedAllowedNodes(): void
    {
        $extension = SmartQuotes::bundle('fr');
        foreach (['"x"', '*"x"*', '["x"](/x)', '> "x"'] as $source) {
            self::assertSame(
                Carve::render($source, ...Opts::render(['extensions' => [$extension]])),
                Carve::render($source, ...Opts::render(['profile' => 'article', 'extensions' => [$extension]])),
                $source,
            );
        }
    }
}

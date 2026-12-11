<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve#7855 ruling: C2-X-084 admits `_` as the first character of an output attribute name, so an authored
 * underscore-leading key (C2-I-030) stays on the `imgFence` image instead of failing the check.
 */
final class UnderscoreOutputAttribute7855Test extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private const OPTIONS = ['extensions' => ['carve.imgFence.img'], 'renderers' => ['carve.imgFence.img' => 'standard']];

    public function testUnderscoreLeadingAuthoredKeyStaysOnTheImage(): void
    {
        $result = Carve::renderWithDiagnostics("{__proto__=x alt=map}\n```img\n<svg/>\n```\n", ...Opts::render(self::OPTIONS));

        $this->assertSame(
            '<img src="data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%2F%3E" alt="map" __proto__="x">',
            $result->html,
        );
        $codes = array_map(static fn ($d): string => $d->code->value, $result->diagnostics);
        $this->assertNotContains('extension-renderer-failed', $codes);
    }

    public function testUnderscoreKeyOnACaptionedImage(): void
    {
        $html = Carve::render("{_a=1 _=2 caption=Cap}\n```img\n<svg/>\n```\n", ...Opts::render(self::OPTIONS));

        $this->assertStringContainsString('_a="1"', $html);
        $this->assertStringContainsString('_="2"', $html);
        $this->assertStringNotContainsString('language-img', $html);
    }
}

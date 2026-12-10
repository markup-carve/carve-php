<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-165: under a profile, a document-level block that writes nothing at its place (a note definition, a link
 * definition, frontmatter) is reported where it stands, on the readonly path. The expected records are the engine
 * path's on typed-api b37d09c8.
 */
final class ProfileSilentBlocksTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: array<array{0: string, 1: string}>}>
     */
    public static function cases(): array
    {
        return [
            'note definition' => [
                "a[^x]\n\n[^x]: n\n\nb\n",
                "<p>a[^x]</p>\n<p>b</p>",
                [['footnote_ref', '/children/0/children/1'], ['footnote', '/children/1']],
            ],
            'link definition' => [
                "Text.\n\n[r]: /u\n",
                '<p>Text.</p>',
                [['link_reference_definition', '/children/1']],
            ],
            'frontmatter' => [
                "---\ntitle: T\n---\n\nText.\n",
                '<p>Text.</p>',
                [['frontmatter', '/children/0']],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $html
     * @param array<array{0: string, 1: string}> $losses
     */
    #[DataProvider('cases')]
    public function testSilentBlockIsReportedOnTheReadonlyPath(string $source, string $html, array $losses): void
    {
        $options = new Options(profile: RenderProfile::Comment);

        $result = Carve::renderWithDiagnostics($source, $options);

        $this->assertNotNull((new ReadonlyHtml())->ofSource($source, $options, true));
        $this->assertSame($html, $result->html);
        $this->assertSame($losses, array_map(static fn (Diagnostic $d): array => [
            substr($d->message, strrpos($d->message, ': ') + 2, -1),
            $d->path,
        ], $result->diagnostics));
    }

    /**
     * @param string $source
     * @param string $html
     * @param array<array{0: string, 1: string}> $losses
     */
    #[DataProvider('cases')]
    public function testStrictLossesRefusesTheRender(string $source, string $html, array $losses): void
    {
        $this->assertNotSame([], $losses);
        $this->assertNotSame('', $html);
        $this->expectException(CarveRenderError::class);

        Carve::render($source, new Options(profile: RenderProfile::Comment, strictLosses: true));
    }
}

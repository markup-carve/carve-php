<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6244: the Markdown export links a mention or a tag that `social` resolves (carve-js#5901).
 */
final class MarkdownSocialPortTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const TEMPLATES = ['mentionUrl' => '/people/{name}', 'tagUrl' => '/tags/{name}'];

    /**
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return string
     */
    private static function markdown(string $source, array $options = []): string
    {
        return (new MarkdownExporter())->export(Carve::parse($source), Opts::of($options))->output;
    }

    public function testResolverDestinationReachesTheMarkdownRenderer(): void
    {
        // 0.1 test: carve-php 0.1.18 tests/TestCase/Extension/MentionsExtensionTest.php,
        // testResolverDestinationReachesTheMarkdownRenderer.
        $social = ['mentionUrl' => '/fallback/{name}', 'resolveMention' => static fn (): string => '/people/42'];
        self::assertSame("[@alice](/people/42)\n", self::markdown('@alice', ['social' => $social]));
        self::assertSame("[@alice](/people/42)\n", Carve::writeTo('markdown', Carve::parse('@alice'), Opts::of(['social' => $social])));
    }

    public function testTagTemplateAndBareTextWithoutUrl(): void
    {
        $linked = self::markdown('@alice and #bug', ['social' => self::TEMPLATES]);
        self::assertSame("[@alice](/people/alice) and [#bug](/tags/bug)\n", $linked);
        self::assertSame("@alice and [#bug](/t/bug)\n", self::markdown('@alice and #bug', ['social' => ['tagUrl' => '/t/{name}']]));
        self::assertSame("@alice\n", self::markdown('@alice'));
        self::assertSame("@alice\n", self::markdown('@alice', ['social' => ['resolveMention' => static fn (): ?string => null]]));
    }

    public function testNoNestedLinkInsideALink(): void
    {
        self::assertSame("[see @alice](/u)\n", self::markdown('[see @alice](/u)', ['social' => self::TEMPLATES]));
    }

    public function testUrlPolicyAppliesToTheResolvedDestination(): void
    {
        $social = ['resolveMention' => static fn (): string => 'javascript:alert(1)'];
        $options = ['social' => $social, 'urlPolicy' => ['deny' => ['javascript']]];
        $result = (new MarkdownExporter())->export(Carve::parse('@alice'), Opts::of($options));
        self::assertSame("[@alice]()\n", $result->output);
        self::assertSame(['destination-denied'], $result->codes());
        $options = ['social' => $social, 'urlPolicy' => ['deny' => ['javascript']], 'profile' => 'comment'];
        self::assertSame("[@alice]()\n", self::markdown('@alice', $options));
    }

    public function testProfileWithoutLinksKeepsTheText(): void
    {
        self::assertSame("@alice\n", self::markdown('@alice', ['social' => self::TEMPLATES, 'profile' => 'minimal']));
        self::assertSame("[@alice](/people/alice)\n", self::markdown('@alice', ['social' => self::TEMPLATES, 'profile' => 'comment']));
    }

    public function testSocialIsAMarkdownExportOptionOnly(): void
    {
        try {
            self::markdown('@a', ['social' => ['mentionUrl' => 1]]);
            self::fail('no CarveOptionError');
        } catch (CarveOptionError $error) {
            self::assertStringContainsString('social', $error->getMessage());
        }
        foreach ([new PlainTextExporter(), new AnsiExporter()] as $exporter) {
            try {
                $exporter->export(Carve::parse('@a'), Opts::of(['social' => self::TEMPLATES]));
                self::fail('no CarveOptionError');
            } catch (CarveOptionError $error) {
                self::assertStringContainsString('unknown option', $error->getMessage());
            }
        }
    }

    public function testReadsBackToTheLinksTheHtmlRenderWrites(): void
    {
        $names = ['alice', 'bob_x', 'a.b', 'x-y', 'ü', 'a_b_c', '_q'];
        $hosts = [
            static fn (string $s): string => $s, static fn (string $s): string => '# ' . $s,
            static fn (string $s): string => '- ' . $s, static fn (string $s): string => '> ' . $s,
            static fn (string $s): string => '| ' . $s . ' |', static fn (string $s): string => '*' . $s . '*',
            static fn (string $s): string => '_a ' . $s . ' b_', static fn (string $s): string => 'x ' . $s . ', y',
            static fn (string $s): string => '[l](/u) ' . $s, static fn (string $s): string => "t[^1]\n\n[^1]: " . $s,
        ];
        $socials = [
            self::TEMPLATES, ['mentionUrl' => 'https://e.com/u/{name}?q=1&r=(2)'],
            ['resolveTag' => static fn (array $r): string => '/t <' . $r['name'] . '>'],
            ['resolveMention' => static fn (array $r): string => '/m/' . $r['name'] . '#x', 'tagUrl' => '/tag/{name}'],
        ];
        $checked = 0;
        foreach ($names as $name) {
            foreach (['@', '#'] as $kind) {
                foreach ($hosts as $host) {
                    foreach ($socials as $social) {
                        foreach ([['', 'full'], ['.', 'comment'], [' z', 'minimal']] as [$tail, $profile]) {
                            $source = $host($kind . $name . $tail) . "\n";
                            $html = Carve::render($source, ...Opts::render(['social' => $social, 'profile' => $profile]));
                            $output = self::markdown($source, ['social' => $social, 'profile' => $profile]);
                            $readBack = Carve::render(Carve::importDocument($output, ...Opts::import(['from' => 'gfm']))->source);
                            self::assertSame(self::anchors($html), self::anchors($readBack), $source . "\n" . $output);
                            $checked++;
                        }
                    }
                }
            }
        }
        self::assertGreaterThanOrEqual(1000, $checked);
    }

    /**
     * The Markdown destination percent-encodes what the HTML attribute escapes, so hrefs compare decoded.
     *
     * @param string $html
     *
     * @return array<string>
     */
    private static function anchors(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"]*)"[^>]*>(.*?)<\/a>/u', $html, $matches, PREG_SET_ORDER);

        return array_map(
            static fn (array $m): string => rawurldecode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5)) . ' ' . $m[2],
            $matches,
        );
    }
}

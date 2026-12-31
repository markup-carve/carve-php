<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-077, C2-N-075: `carve.headingNumbers`, `carve.toc` and `carve.tocPlacement` count the headings a section wraps,
 * and an included heading stands in the place of its include.
 */
final class IncludedHeadings8925Test extends TestCase
{
    /**
     * @var string
     */
    private const FLAT = "::: toc\n:::\n\n# One\n\n# Two\n\n## Sub\n\n### Deep\n\n# Three\n\nSee </#Two> and </#Deep>.\n";

    /**
     * @var string
     */
    private const MAIN = "::: toc\n:::\n\n# One\n\n{{ part }}\n\n# Three\n\nSee </#Two> and </#Deep>.\n";

    /**
     * @var array<string, string>
     */
    private const FILES = ['part' => "# Two\n\n## Sub\n\n{{ deep }}\n", 'deep' => "### Deep\n", 'title' => "# In\n"];

    /**
     * @return array<string, array{\MarkupCarve\Carve\Extension\Bundle}>
     */
    public static function extensions(): array
    {
        return [
            'headingNumbers' => [Navigation::headingNumbers()],
            'toc' => [Navigation::tableOfContents()],
            'tocPlacement' => [Navigation::tocPlacement()],
        ];
    }

    #[DataProvider('extensions')]
    public function testAnIncludedHeadingCountsAsTheSameHeadingInTheDocument(Bundle $extension): void
    {
        self::assertSame($this->render(self::FLAT, $extension), $this->render(self::MAIN, $extension));
    }

    public function testNumbersRunThroughTheIncludes(): void
    {
        $html = $this->render(self::MAIN, Navigation::headingNumbers());

        self::assertSame(5, preg_match_all('~<span class="section-number">([\d.]+)</span> (\w+)~', $html, $found));
        self::assertSame(['One', 'Two', 'Sub', 'Deep', 'Three'], $found[2]);
        self::assertSame(['1', '2', '2.1', '2.1.1', '3'], $found[1]);
        self::assertStringContainsString('See <a href="#Two">Section 2 - Two</a> and <a href="#Deep">Section 2.1.1 - Deep</a>.', $html);
    }

    #[DataProvider('extensions')]
    public function testAHeadingIncludedInAContainerDoesNotCount(Bundle $extension): void
    {
        $html = $this->render("::: toc\n:::\n\n# One\n\n> {{ title }}\n", $extension);

        self::assertStringContainsString('<h1>In</h1>', (string)preg_replace('~ id="[^"]*"~', '', $html));
        self::assertStringNotContainsString('href="#In"', $html);
    }

    public function testADirectiveInAnIncludedFileListsTheWholeDocument(): void
    {
        $flat = "# One\n\n::: toc\n:::\n\n# Two\n";
        $html = $this->render("# One\n\n{{ list }}\n\n# Two\n", Navigation::tocPlacement(), ['list' => "::: toc\n:::\n"]);

        self::assertSame($this->render($flat, Navigation::tocPlacement()), $html);
    }

    #[DataProvider('extensions')]
    public function testAShiftedHeadingCountsWithItsNewLevel(Bundle $extension): void
    {
        $flat = "::: toc\n:::\n\n# One\n\n## In\n";

        self::assertSame($this->render($flat, $extension), $this->render("::: toc\n:::\n\n# One\n\n{{ title @shift:1 }}\n", $extension));
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Extension\Bundle $extension
     * @param array<string, string> $files
     */
    private function render(string $source, Bundle $extension, array $files = self::FILES): string
    {
        return Carve::render($source, new Options(extensions: [$extension], includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        )));
    }
}

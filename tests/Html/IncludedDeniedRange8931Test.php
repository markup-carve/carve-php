<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-138, C2-N-019, C2-N-063: the range of a denied destination is the destination, in an included file too, where
 * it is counted in that file.
 */
final class IncludedDeniedRange8931Test extends TestCase
{
    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function files(): array
    {
        return [
            'a link' => ["some [z](javascript:a) text\n", ['javascript:a']],
            'an image' => ["![i](javascript:a)\n", ['javascript:a']],
            'an autolink' => ["<javascript:a>\n", ['javascript:a']],
            'a reference' => ["[a][x] and ![b][x]\n\n[x]: javascript:zz\n", ['javascript:zz', 'javascript:zz']],
            'a URL in the link text' => ["[javascript:a](javascript:a)\n", ['javascript:a']],
            'a container' => ["> - [z](javascript:a)\n", ['javascript:a']],
            'a byte-order mark' => ["\u{FEFF}é [z](javascript:a)\n", ['javascript:a']],
        ];
    }

    /**
     * @param string $part
     * @param list<string> $spans
     */
    #[DataProvider('files')]
    public function testTheRangeIsTheOneOfTheFileOnItsOwn(string $part, array $spans): void
    {
        $alone = Carve::renderWithDiagnostics($part)->diagnostics;
        self::assertSame($spans, $this->spans($part, $alone));

        foreach (["padding\n\n{{ part }}\n", "> {{ part }}\n"] as $main) {
            $included = Carve::renderWithDiagnostics($main, $this->options(['part' => $part]))->diagnostics;
            self::assertEquals($this->ranges($alone), $this->ranges($included));
            self::assertSame(array_fill(0, count($spans), 'part'), array_map(static fn (Diagnostic $d): ?string => $d->file, $included));
            self::assertEquals($included, Engine::renderWithDiagnostics($main, $this->options(['part' => $part]))->diagnostics);
        }
    }

    public function testADeniedURLOfAnAttributeHasItsOwnRange(): void
    {
        $part = "x [a](/u){ping=\"https:ftp:x ftp:x\"} [b][k]\n\n{srcset=\"ftp:y\"}\n[k]: /v\n";
        $policy = new UrlPolicy(allow: ['https']);
        $alone = Carve::renderWithDiagnostics($part, new Options(urlPolicy: $policy))->diagnostics;
        $included = Carve::renderWithDiagnostics("p\n\n{{ part }}\n", $this->options(['part' => $part], policy: $policy))->diagnostics;

        self::assertSame(['ftp:x', 'ftp:y'], $this->spans($part, $alone));
        self::assertSame($this->ranges($alone), $this->ranges($included));
    }

    public function testASelectionKeepsThePlaceInTheFile(): void
    {
        $part = "one\n\n[a][x] [z](javascript:a)\n\n[x]: javascript:zz\n";
        $entries = Carve::renderWithDiagnostics("{{ part @lines:3-3 }}\n", $this->options(['part' => $part]))->diagnostics;

        self::assertSame(['javascript:zz', 'javascript:a'], $this->spans($part, $entries));
    }

    public function testEachFileIsReadAtItsOwnOffsets(): void
    {
        $files = [
            'part' => "[a](javascript:a)\n\n[x]: javascript:p\n\n[r][x]\n",
            'deep' => "[b](javascript:b)\n\n[r][x]\n\n[x]: javascript:d\n",
        ];
        $main = "[c](javascript:c)\n\n[r][x]\n\n[x]: javascript:m\n\n{{ part }}\n\n{{ deep }}\n";
        foreach ([[], [Navigation::headingPermalinks(), Navigation::tableOfContents()]] as $extensions) {
            $entries = Carve::renderWithDiagnostics($main, $this->options($files, $extensions))->diagnostics;
            $found = [];
            foreach ($entries as $entry) {
                $found[] = $this->spans($entry->file === null ? $main : $files[$entry->file], [$entry])[0];
            }
            self::assertSame(
                ['javascript:c', 'javascript:m', 'javascript:a', 'javascript:p', 'javascript:b', 'javascript:d'],
                $found,
            );
        }
    }

    public function testAKeyOfTheIncludingFileKeepsTheRangeOfTheReference(): void
    {
        $files = ['part' => "text [r][x]\n"];
        $entries = Carve::renderWithDiagnostics("{{ part }}\n\n[x]: javascript:m\n", $this->options($files))->diagnostics;

        self::assertSame(['[r][x]'], $this->spans($files['part'], $entries));
        self::assertSame('part', $entries[0]->file);
    }

    /**
     * @param string $source
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<string>
     */
    private function spans(string $source, array $entries): array
    {
        return array_map(
            static fn (?array $range): string => $range === null ? '' : substr($source, $range[0], $range[1] - $range[0]),
            $this->ranges($entries),
        );
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return list<array{int, int}|null>
     */
    private function ranges(array $entries): array
    {
        return array_values(array_map(
            static fn (Diagnostic $d): ?array => $d->range === null ? null : [$d->range->startOffset, $d->range->endOffset],
            $entries,
        ));
    }

    /**
     * @param array<string, string> $files
     * @param array<\MarkupCarve\Carve\Extension\Bundle> $extensions
     * @param \MarkupCarve\Carve\Option\UrlPolicy $policy
     */
    private function options(array $files, array $extensions = [], UrlPolicy $policy = new UrlPolicy()): Options
    {
        return new Options(extensions: $extensions, urlPolicy: $policy, includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($files[$request->path], $request->path),
        ));
    }
}
